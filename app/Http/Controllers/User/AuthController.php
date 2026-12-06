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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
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

        $daftarRole = Role::where('role_name', 'NOT LIKE', '%admin%')
            ->orderBy('role_name', 'asc')
            ->get();

        $daftarRumahMeter = Station::where('type', 'rumah_meter')
            ->orderBy('kode_stasiun', 'asc')
            ->get();

        return view('auth.register', compact('daftarStasiun', 'daftarRole', 'daftarRumahMeter'));
    }

    // Menampilkan formulir pemulihan kata sandi
    public function showForgotForm()
    {
        return view('auth.forgot');
    }

    // Memproses registrasi akun karyawan baru
    public function registerWeb(Request $request)
    {
        // 1. ATURAN VALIDASI MULTI-ROLE & DATA UTAMA
        $request->validate([
            'nip' => 'nullable|string|max:50|unique:users,nip',
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'roles' => 'required_without:role_id|array|min:1',
            'roles.*' => 'exists:roles,id',
            'role_id' => 'nullable|exists:roles,id',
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
            'schedule_type.required' => 'Silakan tentukan jadwal kerja Anda.',
            'schedule_type.in' => 'Tipe jadwal kerja yang dipilih tidak valid.',
            'current_shift_choice.required_if' => 'Silakan tentukan shift awal untuk jadwal roster.',
            'current_shift_choice.in' => 'Pilihan shift awal roster tidak valid.',
        ]);

        // Ambil daftar ID role terpilih
        $roleIds = [];
        if ($request->has('roles') && is_array($request->roles)) {
            $roleIds = array_map('intval', $request->roles);
        } elseif ($request->filled('role_id')) {
            $roleIds = [(int)$request->role_id];
        }

        $primaryRoleId = !empty($roleIds) ? $roleIds[0] : null;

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

        // 3. SINKRONISASI SELURUH ROLES KE PIVOT ROLE_USER
        if (!empty($roleIds)) {
            $syncData = [];
            foreach ($roleIds as $idx => $rId) {
                $syncData[$rId] = ['is_primary' => ($idx === 0)];
            }
            $user->roles()->sync($syncData);
        }

        // 4. SINKRONISASI RUMAH METER JIKA USER MEMILIKI ROLE PIPELINE
        $isPipelineRole = Role::whereIn('id', $roleIds)
            ->where(function ($q) {
                $q->where('role_name', 'LIKE', '%PIPELINE%')
                  ->orWhere('id', 14);
            })->exists();

        if ($isPipelineRole && $request->has('assigned_stations')) {
            $user->assignedStations()->sync($request->assigned_stations ?? []);
        }

        // Audit Log Registrasi
        Log::info("User baru berhasil terdaftar (Multi-Role): ID {$user->id}, Email: {$user->email}, Roles: " . implode(',', $roleIds));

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

    // Mengirimkan kode OTP pemulihan kata sandi ke email pengguna (AJAX)
    public function sendOtpMailWeb(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        // Rate limiting kirim OTP email
        $throttleKey = 'send-otp-email:'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 3)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Terlalu banyak permintaan OTP. Silakan tunggu beberapa menit.',
            ], 429);
        }
        RateLimiter::hit($throttleKey, 300);

        $user = User::where('email', $request->email)->first();

        // Generate OTP 6 digit
        $otp = random_int(100000, 999999);

        if ($user) {
            // Simpan hash OTP di sesi
            session([
                'reset_email' => $request->email,
                'reset_otp_hash' => Hash::make($otp),
                'reset_otp_expires' => now()->addMinutes(5),
            ]);

            try {
                Mail::raw('Kode OTP Pemulihan Akun Anda: '.$otp, function ($message) use ($request) {
                    $message->to($request->email)->subject('Kode OTP Lupa Password');
                });
                Log::info("OTP Reset Password berhasil dikirim ke email: {$request->email}");
            } catch (\Exception $e) {
                Log::error("Gagal mengirim email OTP ke {$request->email}: ".$e->getMessage());
            }
        }

        // Respon seragam untuk mencegah enumerasi email
        return response()->json([
            'status' => 'success',
            'message' => 'Jika email Anda terdaftar dalam sistem, kami telah mengirimkan kode OTP ke email tersebut.',
        ]);
    }

    // Alias fungsi pengiriman OTP email
    public function sendOtpWeb(Request $request)
    {
        return $this->sendOtpMailWeb($request);
    }

    // Memverifikasi kode OTP email untuk alur reset kata sandi
    public function verifyOtpMailWeb(Request $request)
    {
        $request->validate(['email' => 'required|email', 'otp' => 'required|numeric']);

        // [L-02 FIX] Rate limiting percobaan verifikasi OTP email (maksimal 5 kali percobaan per menit)
        $throttleKey = 'verify-otp-email:' . strtolower($request->input('email')) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            return response()->json([
                'status'  => 'error',
                'message' => "Terlalu banyak percobaan verifikasi OTP yang salah. Coba lagi dalam {$seconds} detik.",
            ], 429);
        }

        $sessionOtpHash = session('reset_otp_hash');
        $sessionEmail = session('reset_email');
        $sessionExpires = session('reset_otp_expires');

        if (! $sessionOtpHash || $sessionEmail !== $request->email || now()->greaterThan(Carbon::parse($sessionExpires))) {
            return response()->json(['status' => 'error', 'message' => 'Kode OTP sudah kedaluwarsa atau tidak valid.'], 400);
        }

        if (! Hash::check($request->otp, $sessionOtpHash)) {
            RateLimiter::hit($throttleKey, 60);
            Log::warning("Gagal verifikasi OTP email untuk: {$request->email} dari IP: {$request->ip()}");
            return response()->json(['status' => 'error', 'message' => 'Kode OTP salah.'], 400);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        session([
            'otp_verified_for' => $request->email,
            'otp_verified_expires' => now()->addMinutes(10),
        ]);

        return response()->json(['status' => 'success', 'message' => 'OTP Benar! Silakan masukkan kata sandi baru.']);
    }

    // Menyimpan kata sandi baru setelah OTP email terverifikasi
    public function forgotWeb(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);

        $verifiedEmail = session('otp_verified_for');
        $verifiedExpires = session('otp_verified_expires');

        if (! $verifiedEmail || $verifiedEmail !== $request->email || now()->greaterThan(Carbon::parse($verifiedExpires))) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Aksi tidak valid atau batas waktu verifikasi OTP telah habis.',
                ], 422);
            }

            return redirect()->route('forgot')->withErrors([
                'email' => 'Aksi tidak valid atau batas waktu verifikasi OTP telah habis.',
            ]);
        }

        $user = User::where('email', $request->email)->first();
        if ($user) {
            $user->forceFill([
                'password' => Hash::make($request->password),
                'remember_token' => Str::random(60),
            ])->save();
            $telemetry = app(SecurityTelemetryService::class);
            $telemetry->revokeAllUserTokens($user, 'legacy_password_reset_web', $user->id);
            $telemetry->record('password_reset', 'medium', "Kata sandi berhasil di-reset untuk User ID {$user->id}.", [
                'request' => $request,
                'user_id' => $user->id,
                'context' => ['email' => $request->email],
            ]);
        }

        session()->forget(['reset_email', 'reset_otp_hash', 'reset_otp_expires', 'otp_verified_for', 'otp_verified_expires']);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'status' => 'success',
                'message' => 'Kata sandi berhasil diperbarui. Silakan login.',
            ]);
        }

        return redirect()->route('login')->with('success', 'Kata sandi berhasil diperbarui. Silakan login.');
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
