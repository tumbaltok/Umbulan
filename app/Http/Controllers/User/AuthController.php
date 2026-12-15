<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\User\Role;
use App\Models\User\Station;
use App\Models\User\User;
use App\Services\SecurityTelemetryService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    // Menampilkan halaman pendaftaran (registrasi) pengguna baru
    public function showRegisterForm()
    {
        $daftarStasiun = Station::where('type', '!=', 'rumah_meter')
            ->orderBy('type', 'asc')
            ->orderBy('name', 'asc')
            ->get();

        $daftarRole = $this->selfRegisterableRolesQuery()
            ->orderBy('role_name', 'asc')
            ->get();

        $daftarRumahMeter = Station::where('type', 'rumah_meter')
            ->orderBy('kode_stasiun', 'asc')
            ->get();

        return view('auth.register', compact('daftarStasiun', 'daftarRole', 'daftarRumahMeter'));
    }

    /**
     * Daftar kata kunci role eksekutif/administrator yang dilarang dipilih lewat registrasi mandiri.
     *
     * @return array<int, string>
     */
    protected function blockedSelfRegistrationRoleKeywords(): array
    {
        return [
            'ADMIN',
            'ADVISOR',
            'EXCECUTIVE',
            'EXECUTIVE',
            'GENERAL MANAGER',
            'BOD',
            'DIREKTUR',
            'DIRECTOR',
            'PRESIDENT',
        ];
    }

    protected function selfRegisterableRolesQuery()
    {
        $query = Role::query();

        foreach ($this->blockedSelfRegistrationRoleKeywords() as $keyword) {
            $query->whereRaw('UPPER(role_name) NOT LIKE ?', ['%' . $keyword . '%']);
        }

        return $query;
    }

    protected function isBlockedSelfRegistrationRole(Role $role): bool
    {
        $roleName = strtoupper(trim((string) $role->role_name));

        foreach ($this->blockedSelfRegistrationRoleKeywords() as $keyword) {
            if (str_contains($roleName, $keyword)) {
                return true;
            }
        }

        return false;
    }

    // Memproses registrasi akun karyawan baru
    public function registerWeb(Request $request)
    {
        // 1. ATURAN VALIDASI SINGLE-ROLE & DATA UTAMA
        $request->validate([
            'nip' => 'nullable|string|max:50|unique:users,nip',
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'roles' => 'required_without:role_id|nullable|array|size:1',
            'roles.*' => 'integer|exists:roles,id',
            'role_id' => 'required_without:roles|nullable|integer|exists:roles,id',
            'gender_id' => 'nullable',
            'gender' => 'nullable|in:Laki-laki,Perempuan,Pria,Wanita',
            'station_id' => 'required|exists:stations,id',
            'assigned_stations' => 'nullable|array',
            'assigned_stations.*' => 'exists:stations,id',
            'schedule_type' => 'required|in:normal,roster',
            'current_shift_choice' => 'required_if:schedule_type,roster|nullable|in:pagi,malam,libur',
            'roster_start_date' => 'nullable|date_format:Y-m-d',
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ], [
            'role_id.required_without' => 'Silakan pilih tepat 1 peran/jabatan kerja.',
            'roles.required_without' => 'Silakan pilih tepat 1 peran/jabatan kerja.',
            'roles.size' => 'Setiap pendaftar hanya diperbolehkan memilih tepat 1 peran/jabatan kerja.',
            'schedule_type.required' => 'Silakan tentukan jadwal kerja Anda.',
            'schedule_type.in' => 'Tipe jadwal kerja yang dipilih tidak valid.',
            'current_shift_choice.required_if' => 'Silakan tentukan shift awal untuk jadwal roster.',
            'current_shift_choice.in' => 'Pilihan shift awal roster tidak valid.',
        ]);

        // Ambil tepat 1 ID role terpilih (menolak pemilihan lebih dari 1 jabatan)
        $submittedRoleIds = [];
        if ($request->filled('role_id')) {
            $submittedRoleIds[] = (int) $request->role_id;
        }
        if ($request->has('roles') && is_array($request->roles)) {
            foreach ($request->roles as $rId) {
                if ($rId !== null && $rId !== '') {
                    $submittedRoleIds[] = (int) $rId;
                }
            }
        }
        $roleIds = array_values(array_unique(array_filter($submittedRoleIds, fn ($id) => $id > 0)));

        if (count($roleIds) !== 1) {
            $errorField = $request->has('roles') ? 'roles' : 'role_id';

            return back()->withErrors([
                $errorField => 'Setiap pendaftar hanya diperbolehkan memilih tepat 1 peran/jabatan kerja.',
            ])->withInput($request->except(['password', 'password_confirmation']));
        }

        $primaryRoleId = $roleIds[0];

        $selectedRole = Role::find($primaryRoleId);
        if (!$selectedRole || $this->isBlockedSelfRegistrationRole($selectedRole)) {
            $errorField = $request->has('roles') ? 'roles' : 'role_id';

            return back()->withErrors([
                $errorField => 'Jabatan pimpinan atau administrator tidak dapat dipilih melalui pendaftaran mandiri.',
            ])->withInput($request->except(['password', 'password_confirmation']));
        }

        // Tentukan konfigurasi jadwal kerja berdasarkan tipe yang dipilih
        $scheduleType = $request->schedule_type;
        $normalWorkDays = null;
        $normalCheckIn = null;
        $normalCheckOut = null;
        $rosterStartDate = null;

        if ($scheduleType === 'normal' || $scheduleType === 'reguler_5_hari') {
            $scheduleType = 'normal';
            $normalWorkDays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'];
            $normalCheckIn = '07:00:00';
            $normalCheckOut = '16:00:00';
        } elseif ($scheduleType === 'roster') {
            $selectedShift = $request->input('current_shift_choice');
            if ($selectedShift) {
                $now = Carbon::now('Asia/Jakarta');
                $currentTuesday = $now->copy()->startOfWeek(Carbon::TUESDAY)->setTime(7, 0, 0);

                if ($now->dayOfWeekIso === Carbon::TUESDAY && $now->lt($currentTuesday)) {
                    $currentTuesday->subWeek();
                }

                if ($currentTuesday->gt($now)) {
                    $currentTuesday->subWeek();
                }

                switch ($selectedShift) {
                    case 'pagi':
                        $rosterStartDate = $currentTuesday->copy()->format('Y-m-d');
                        break;
                    case 'malam':
                        $rosterStartDate = $currentTuesday->copy()->subWeek()->format('Y-m-d');
                        break;
                    case 'libur':
                        $rosterStartDate = $currentTuesday->copy()->subWeeks(2)->format('Y-m-d');
                        break;
                }
            } elseif ($request->filled('roster_start_date')) {
                $rosterStartDate = Carbon::parse($request->roster_start_date, 'Asia/Jakarta')->format('Y-m-d');
            } else {
                $rosterStartDate = Carbon::now('Asia/Jakarta')->startOfWeek(Carbon::TUESDAY)->format('Y-m-d');
            }
        }

        // 2. SIMPAN USER BARU (Semua pendaftar web tanpa terkecuali murni Level 3 / Staf Biasa demi keamanan)
        $user = User::create([
            'nip' => $request->nip,
            'name' => $request->name,
            'email' => $request->email,
            'role_id' => $primaryRoleId,
            'level' => 3,
            'gender' => $request->gender ?? (($request->gender_id == 2) ? 'Perempuan' : 'Laki-laki'),
            'gender_id' => $request->gender_id ?? (($request->gender === 'Perempuan') ? 2 : 1),
            'station_id' => $request->station_id,
            'schedule_type' => $scheduleType,
            'normal_work_days' => $normalWorkDays,
            'normal_check_in' => $normalCheckIn,
            'normal_check_out' => $normalCheckOut,
            'roster_start_date' => $rosterStartDate,
            'password' => Hash::make($request->password),
        ]);

        // 3. SINKRONISASI ROLE UTAMA KE PIVOT ROLE_USER
        $user->roles()->sync([$primaryRoleId => ['is_primary' => true]]);

        // 4. SINKRONISASI RUMAH METER JIKA USER MEMILIKI ROLE PIPELINE
        $isPipelineRole = Role::where('id', $primaryRoleId)
            ->where(function ($q) {
                $q->where('role_name', 'LIKE', '%PIPELINE%')
                  ->orWhere('id', 14);
            })->exists();

        if ($isPipelineRole && $request->has('assigned_stations')) {
            $user->assignedStations()->sync($request->assigned_stations ?? []);
        }

        // Audit Log Registrasi
        Log::info("User baru berhasil terdaftar (Single-Role): ID {$user->id}, Email: {$user->email}, Role ID: {$primaryRoleId}");

        // Kirim Notifikasi Verifikasi Email Bawaan Laravel via Registered Event
        event(new Registered($user));

        // Arahkan ke Halaman Login
        return redirect()->route('login')->with('success', 'Pendaftaran berhasil! Silakan periksa email Anda untuk melakukan verifikasi akun sebelum login.');
    }

    // Menangani autentikasi login pengguna via Web
    public function loginWeb(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $telemetry = app(SecurityTelemetryService::class);
        $emailNormalized = strtolower(trim((string) $request->input('email')));

        // Proteksi anti password-spraying per IP (maksimal 10 percobaan gagal per 5 menit) dan per email|IP (maksimal 5x per menit)
        $ipSprayKey = 'login-ip-spray:' . $request->ip();
        $throttleKey = 'login-attempt:' . $emailNormalized . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($ipSprayKey, 10)) {
            $seconds = RateLimiter::availableIn($ipSprayKey);
            $telemetry->record(
                'password_spray_detected',
                'high',
                "Terdeteksi indikasi password spraying atau brute force masif dari IP {$request->ip()}.",
                [
                    'request' => $request,
                    'status_code' => 429,
                    'soar_action' => 'ip_rate_limited',
                    'context' => ['email' => $emailNormalized, 'retry_after' => $seconds],
                ]
            );

            return back()->withErrors([
                'email' => "Terlalu banyak percobaan login yang gagal dari jaringan Anda. Silakan coba lagi dalam {$seconds} detik.",
            ])->withInput($request->only('email'));
        }

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $telemetry->record(
                'login_throttled',
                'medium',
                "Batas percobaan login gagal terlampaui dari IP {$request->ip()}.",
                [
                    'request' => $request,
                    'status_code' => 429,
                    'soar_action' => 'account_rate_limited',
                    'context' => ['email' => $emailNormalized, 'retry_after' => $seconds],
                ]
            );

            return back()->withErrors([
                'email' => "Terlalu banyak percobaan login yang gagal. Silakan coba lagi dalam {$seconds} detik.",
            ])->withInput($request->only('email'));
        }

        // Remember Me nonaktif secara default demi keamanan sesi
        $remember = $request->boolean('remember', false);

        if (Auth::attempt($credentials, $remember)) {
            RateLimiter::clear($throttleKey);
            $request->session()->regenerate();

            $telemetry->record(
                'login_success',
                'info',
                "User ID " . Auth::id() . " berhasil login via Web.",
                [
                    'request' => $request,
                    'user_id' => Auth::id(),
                    'status_code' => 200,
                    'context' => ['email' => $emailNormalized, 'remember' => $remember],
                ]
            );

            return redirect()->intended('/dashboard');
        }

        RateLimiter::hit($throttleKey, 60);
        RateLimiter::hit($ipSprayKey, 300);

        $telemetry->record(
            'login_failed',
            'medium',
            "Gagal login web untuk akun {$telemetry->maskEmail($emailNormalized)} dari IP {$request->ip()}.",
            [
                'request' => $request,
                'user_id' => null,
                'status_code' => 401,
                'context' => ['email' => $emailNormalized],
            ]
        );

        return back()->withErrors([
            'email' => 'Kombinasi Email atau Password salah!',
        ])->withInput($request->only('email'));
    }

    // Menangani proses keluar (logout) dan pembersihan token sesi
    public function logoutWeb(Request $request)
    {
        $user = Auth::guard('web')->user();

        if ($user) {
            Log::info("User ID {$user->id} ({$user->email}) melakukan logout.");
            // Reset remember token di database agar token lama tidak dapat disalahgunakan
            $user->setRememberToken(null);
            $user->saveQuietly();
        }

        $recallerName = Auth::guard('web')->getRecallerName();

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login')
            ->withHeaders([
                'Cache-Control' => 'no-cache, no-store, max-age=0, must-revalidate',
                'Pragma' => 'no-cache',
                'Expires' => 'Sun, 02 Jan 1990 00:00:00 GMT',
            ])
            ->withoutCookie($recallerName);
    }
}
