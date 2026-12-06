<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\User\Gender;
use App\Models\User\Role;
use App\Models\User\Station;
use App\Models\User\User;
use App\Services\SecurityTelemetryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;

class AccountController extends Controller
{
    /**
     * Mengecek apakah akun memiliki wewenang penuh Administrator.
     */
    protected function isAdminUser(User $user): bool
    {
        return $user->isLevel1()
            || (int) $user->role_id === 1
            || $user->hasRole('ADMIN')
            || $user->roles->contains('id', 1);
    }
    // Menampilkan halaman pengaturan akun dan profil pengguna
    public function index()
    {
        $user = User::with(['roles', 'role', 'station', 'assignedStations'])->find(Auth::id());

        // Ambil data stasiun kerja utama (selain Rumah Meter)
        $daftarStasiun = Station::where('type', '!=', 'rumah_meter')
            ->orderBy('name', 'asc')
            ->get();

        // Data jenis kelamin (gender)
        $daftarGender = Gender::all();

        // Data peran/jabatan non-admin
        $daftarRole = Role::where('role_name', 'NOT LIKE', '%admin%')
            ->orderBy('id', 'asc')
            ->orderBy('role_name', 'asc')
            ->get();

        // Data stasiun Rumah Meter untuk penugasan peran Pipeline
        $daftarRumahMeter = Station::where('type', 'rumah_meter')
            ->orderBy('kode_stasiun', 'asc')
            ->get();

        // Data administrator aktif untuk kontak email penyesuaian jadwal
        $adminUsers = User::where(function ($q) {
                $q->where('role_id', 1)
                  ->orWhere('level', 1)
                  ->orWhereHas('role', function ($r) {
                      $r->where('role_name', 'LIKE', '%ADMIN%');
                  })
                  ->orWhereHas('roles', function ($r) {
                      $r->where('roles.id', 1)->orWhere('roles.role_name', 'LIKE', '%ADMIN%');
                  });
            })
            ->whereNotNull('email')
            ->with(['role', 'roles', 'station'])
            ->orderBy('name', 'asc')
            ->get();

        // Cek hak akses administrator
        $isAdmin = $this->isAdminUser($user);

        return view('pengaturan.index', compact(
            'user',
            'daftarStasiun',
            'daftarGender',
            'daftarRole',
            'daftarRumahMeter',
            'adminUsers',
            'isAdmin'
        ));
    }

    // Memperbarui informasi profil, kata sandi, jadwal kerja, foto, dan tanda tangan digital
    public function update(Request $request)
    {
        $user = User::find(Auth::id());

        if (! $user) {
            return redirect()->back()->withErrors('Pengguna tidak ditemukan.');
        }

        // LOGIKA HAPUS FOTO PROFIL
        if ($request->has('delete_photo') && $request->delete_photo == '1') {
            if ($user->profile_photo && Storage::disk('public')->exists($user->profile_photo)) {
                Storage::disk('public')->delete($user->profile_photo);
            }
            $user->update(['profile_photo' => null]);

            return redirect()->back()->with('success', 'Foto profil berhasil dihapus.');
        }

        // LOGIKA HAPUS TTD
        if ($request->has('delete_signature') && $request->delete_signature == '1') {
            if ($user->signature && Storage::disk('public')->exists($user->signature)) {
                Storage::disk('public')->delete($user->signature);
            }
            $user->update(['signature' => null]);

            return redirect()->back()->with('success', 'Tanda tangan digital berhasil dihapus.');
        }

        // VALIDASI LENGKAP
        $request->validate([
            'nip' => 'nullable|string|max:50',
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email,'.$user->id,
            'gender_id' => 'nullable|integer',
            'station_id' => 'nullable|integer|exists:stations,id',
            'level' => 'nullable|integer|in:1,2,3',
            'role_id' => 'nullable|integer|exists:roles,id',
            'role' => 'nullable|string|max:255',
            'roles' => 'nullable|array',
            'roles.*' => 'exists:roles,id',
            'assigned_stations' => 'nullable|array',
            'assigned_stations.*' => 'exists:stations,id',
            'profile_photo' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
            'signature' => 'nullable|image|mimes:png,jpg,jpeg|max:2048',
            'current_password' => 'nullable|required_with:new_password',
            'new_password' => ['nullable', 'confirmed', Password::min(8)->letters()->numbers()],
            'schedule_type' => 'nullable|in:normal,roster,reguler_5_hari',
            'roster_start_date' => 'nullable|date',
        ]);

        try {
            $updateData = [];

            if ($request->has('nip')) {
                $updateData['nip'] = $request->nip;
            }
            if ($request->has('name')) {
                $updateData['name'] = $request->name;
            }

            // CEK PERUBAHAN EMAIL
            if ($request->has('email')) {
                if ($request->email !== $user->email) {
                    $updateData['email'] = $request->email;
                    $updateData['email_verified_at'] = null;
                }
            }

            // CEK APAKAH PENGGUNA MEMILIKI HAK AKSES ADMINISTRATOR (LEVEL 1 / ROLE ADMIN)
            $isAdmin = $this->isAdminUser($user);

            // [H-03 & C-05 FIX] PROTEKSI INTEGRITAS DATA:
            // Field sensitif (gender_id, station_id, level, role, roles) HANYA dapat diubah oleh Administrator (Level 1)
            if ($isAdmin) {
                if ($request->filled('gender_id')) {
                    $updateData['gender_id'] = $request->gender_id;
                }
                if ($request->has('station_id')) {
                    $updateData['station_id'] = $request->station_id;
                }
                if ($request->filled('level')) {
                    $newLevel = (int)$request->level;
                    if ($user->level !== $newLevel) {
                        Log::warning("[SEC-05 AUDIT] Mutasi level akun: User ID {$user->id} ({$user->name}) diubah dari Level {$user->level} menjadi Level {$newLevel} oleh User ID " . Auth::id());
                    }
                    $updateData['level'] = $newLevel;
                }

                // LOGIKA PENYIMPANAN ROLE / JABATAN (HANYA ADMIN)
                $roleQuery = Role::query();
                if ($request->filled('role')) {
                    $inputNames = array_filter(array_map('trim', explode(',', $request->role)));
                    if (!empty($inputNames)) {
                        $validRoleIds = (clone $roleQuery)->where(function ($q) use ($inputNames) {
                                foreach ($inputNames as $rName) {
                                    $q->orWhereRaw('LOWER(role_name) = ?', [strtolower($rName)]);
                                }
                            })
                            ->pluck('id')
                            ->toArray();

                        if (!empty($validRoleIds)) {
                            $syncData = [];
                            foreach ($validRoleIds as $idx => $rId) {
                                $syncData[$rId] = ['is_primary' => ($idx === 0)];
                            }
                            $user->roles()->sync($syncData);
                            $updateData['role_id'] = $validRoleIds[0];
                        }
                    }
                } elseif ($request->has('roles') && is_array($request->roles)) {
                    $validRoleIds = (clone $roleQuery)->whereIn('id', $request->roles)
                        ->pluck('id')
                        ->toArray();
                    if (!empty($validRoleIds)) {
                        $syncData = [];
                        foreach ($validRoleIds as $idx => $rId) {
                            $syncData[$rId] = ['is_primary' => ($idx === 0)];
                        }
                        $user->roles()->sync($syncData);
                        $updateData['role_id'] = $validRoleIds[0];
                    }
                } elseif ($request->has('role_id') && ! empty($request->role_id)) {
                    $selectedRole = (clone $roleQuery)->find($request->role_id);
                    if ($selectedRole) {
                        $updateData['role_id'] = $request->role_id;
                        $user->roles()->sync([$request->role_id => ['is_primary' => true]]);
                    }
                }

            }

            // [SEC-03 FIX & ANTI-CHEATING] PROTEKSI JADWAL KERJA:
            // 1. Karyawan biasa HANYA dapat menyetel jadwal kerja saat pertama kali (ketika schedule_type masih kosong).
            // 2. Jika sudah pernah di-set, jadwal kerja TERKUNCI PERMANEN untuk karyawan biasa guna mencegah kecurangan/cheating absensi.
            // 3. Perubahan jadwal yang sudah terisi HANYA dapat dilakukan oleh Administrator (Level 1 / Role Admin).
            $canSetSchedule = $isAdmin || empty($user->schedule_type);

            if ($canSetSchedule && $request->has('schedule_type') && ! empty($request->schedule_type)) {
                $scheduleType = $request->schedule_type;
                if ($scheduleType === 'reguler_5_hari') {
                    $scheduleType = 'normal';
                }
                $updateData['schedule_type'] = $scheduleType;

                if ($scheduleType === 'normal') {
                    $updateData['normal_work_days'] = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'];
                    $updateData['normal_check_in'] = '07:00:00';
                    $updateData['normal_check_out'] = '16:00:00';
                    $updateData['roster_start_date'] = null;
                } elseif ($scheduleType === 'roster') {
                    if ($request->filled('roster_start_date')) {
                        $updateData['roster_start_date'] = $request->roster_start_date;
                    } else {
                        $updateData['roster_start_date'] = Carbon::now('Asia/Jakarta')->startOfWeek(Carbon::TUESDAY)->format('Y-m-d');
                    }
                    $updateData['normal_work_days'] = null;
                    $updateData['normal_check_in'] = null;
                    $updateData['normal_check_out'] = null;
                }
            } elseif (! $canSetSchedule && $request->has('schedule_type') && $request->schedule_type !== $user->schedule_type) {
                Log::warning("[SEC-03 AUDIT] Upaya manipulasi jadwal kerja terkunci oleh User ID {$user->id} ({$user->name}) berhasil dicegah.");
            }

            // SIMPAN PASSWORD BARU & CABUT TOKEN API LAMA
            $passwordChanged = false;
            if ($request->filled('new_password')) {
                if (! Hash::check($request->current_password, $user->password)) {
                    return back()->withErrors(['current_password' => 'Password lama yang Anda masukkan salah.'])->withInput();
                }
                $updateData['password'] = Hash::make($request->new_password);
                $updateData['remember_token'] = \Illuminate\Support\Str::random(60);
                $passwordChanged = true;
            }

            // UPLOAD FOTO PROFIL
            if ($request->hasFile('profile_photo')) {
                if ($user->profile_photo && Storage::disk('public')->exists($user->profile_photo)) {
                    Storage::disk('public')->delete($user->profile_photo);
                }
                $updateData['profile_photo'] = $request->file('profile_photo')->store('profile_photos', 'public');
            }

            // UPLOAD & PROSES TTD OTOMATIS TRANSPARAN
            if ($request->hasFile('signature')) {
                $file = $request->file('signature');

                if ($user->signature && Storage::disk('public')->exists($user->signature)) {
                    Storage::disk('public')->delete($user->signature);
                }

                $transparentImageData = $this->makeSignatureBackgroundTransparent($file->getPathname());

                if ($transparentImageData) {
                    $filename = 'signatures/ttd_' . $user->id . '_' . time() . '.png';
                    Storage::disk('public')->put($filename, $transparentImageData);
                    $updateData['signature'] = $filename;
                } else {
                    $updateData['signature'] = $file->store('signatures', 'public');
                }
            }

            $user->update($updateData);

            if ($passwordChanged) {
                app(SecurityTelemetryService::class)->revokeAllUserTokens($user, 'password_changed_web', $user->id);
            }

            // SINKRONISASI RUMAH METER (KHUSUS ROLE AREA (PIPELINE) & ADMIN ONLY)
            if ($isAdmin) {
                $isPipeline = $user->fresh()->hasRole('AREA (PIPELINE)') || $user->fresh()->hasRole(14);
                if ($isPipeline && $request->has('assigned_stations')) {
                    $user->assignedStations()->sync($request->assigned_stations ?? []);
                }
            }

            return redirect()->back()->with('success', 'Informasi akun dan pengaturan profil berhasil diperbarui!');
        } catch (\Throwable $e) {
            Log::error("Gagal update profil user ID {$user->id}: " . $e->getMessage());
            return back()->withErrors(['error' => 'Terjadi kesalahan saat memperbarui profil. Silakan coba kembali.'])->withInput();
        }
    }

    // Mengubah latar belakang gambar tanda tangan menjadi transparan secara otomatis
    private function makeSignatureBackgroundTransparent(string $filePath)
    {
        $info = @getimagesize($filePath);
        if (! $info) {
            return null;
        }

        switch ($info['mime']) {
            case 'image/jpeg':
            case 'image/jpg':
                $src = @imagecreatefromjpeg($filePath);
                break;
            case 'image/png':
                $src = @imagecreatefrompng($filePath);
                break;
            default:
                return null;
        }

        if (! $src) {
            return null;
        }

        $width = imagesx($src);
        $height = imagesy($src);

        $dst = imagecreatetruecolor($width, $height);
        imagecopy($dst, $src, 0, 0, 0, 0, $width, $height);
        imagedestroy($src);

        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);

        for ($x = 0; $x < $width; $x++) {
            for ($y = 0; $y < $height; $y++) {
                $rgb = imagecolorat($dst, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;

                if ($r > 180 && $g > 180 && $b > 180) {
                    imagesetpixel($dst, $x, $y, $transparent);
                }
            }
        }

        ob_start();
        imagepng($dst);
        $imageData = ob_get_clean();

        imagedestroy($dst);

        return $imageData;
    }

    // Mengatur shift awal roster karyawan
    public function setInitialShift(Request $request)
    {
        $request->validate([
            'current_shift_choice' => ['required', 'in:pagi,malam,libur'],
        ]);

        $user = $request->user();
        if (!$this->isAdminUser($user) && !empty($user->schedule_type)) {
            app(SecurityTelemetryService::class)->record(
                'schedule_lock_bypass_attempt',
                'high',
                "[SEC-03 AUDIT] Upaya bypass penguncian shift awal oleh User ID {$user->id}.",
                ['request' => $request, 'user_id' => $user->id, 'status_code' => 403, 'soar_action' => 'blocked_403']
            );
            abort(403, 'Jadwal kerja terkunci permanen. Hubungi Administrator apabila terdapat kesalahan atau mutasi shift dinas.');
        }
        $now = Carbon::now('Asia/Jakarta');

        // Tentukan acuan hari Selasa pergantian roster shift
        $currentTuesday = $now
            ->copy()
            ->startOfWeek(Carbon::TUESDAY)
            ->setTime(7, 0, 0);

        if (
            $now->dayOfWeekIso === Carbon::TUESDAY &&
            $now->lt($currentTuesday)
        ) {
            $currentTuesday->subWeek();
        }

        if ($currentTuesday->gt($now)) {
            $currentTuesday->subWeek();
        }

        $selectedShift = $request->input('current_shift_choice');

        // Hitung tanggal acuan mundur berdasarkan pilihan shift saat ini
        switch ($selectedShift) {
            case 'pagi':
                $rosterStartDate = $currentTuesday->copy();
                break;
            case 'malam':
                $rosterStartDate = $currentTuesday->copy()->subWeek();
                break;
            case 'libur':
                $rosterStartDate = $currentTuesday->copy()->subWeeks(2);
                break;
            default:
                abort(422, 'Shift tidak valid.');
        }

        $user->update([
            'schedule_type' => 'roster',
            'roster_start_date' => $rosterStartDate->format('Y-m-d'),
        ]);

        return redirect()
            ->back()
            ->with('success', 'Shift berhasil dikonfirmasi. Rotasi otomatis setiap Selasa pukul 07:00 WIB.');
    }

    // Memperbarui pengaturan jadwal kerja karyawan (tipe Normal atau Roster)
    public function updateSchedule(Request $request)
    {
        $request->validate([
            'schedule_type' => ['required', 'in:normal,roster,reguler_5_hari'],
            'current_shift_choice' => ['nullable', 'in:pagi,malam,libur'],
            'roster_start_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $user = $request->user();
        if (!$this->isAdminUser($user) && !empty($user->schedule_type)) {
            app(SecurityTelemetryService::class)->record(
                'schedule_lock_bypass_attempt',
                'high',
                "[SEC-03 AUDIT] Upaya bypass penguncian jadwal kerja oleh User ID {$user->id}.",
                ['request' => $request, 'user_id' => $user->id, 'status_code' => 403, 'soar_action' => 'blocked_403']
            );
            abort(403, 'Jadwal kerja Anda terkunci permanen. Hubungi Administrator apabila terdapat kesalahan atau mutasi dinas resmi.');
        }

        $scheduleType = $request->schedule_type;
        if ($scheduleType === 'reguler_5_hari') {
            $scheduleType = 'normal';
        }

        $updateData = [
            'schedule_type' => $scheduleType,
        ];

        // Tipe 1: Normal (Senin - Jumat, 07:00 - 16:00, Sabtu-Minggu OFF)
        if ($scheduleType === 'normal') {
            $updateData['normal_work_days'] = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'];
            $updateData['normal_check_in'] = '07:00:00';
            $updateData['normal_check_out'] = '16:00:00';
            $updateData['roster_start_date'] = null;
        } elseif ($scheduleType === 'roster') {
            // Tipe 2: Roster / Shift (Rotasi 3 mingguan setiap Selasa pukul 07:00 WIB)
            $updateData['normal_work_days'] = null;
            $updateData['normal_check_in'] = null;
            $updateData['normal_check_out'] = null;

            $selectedShift = $request->input('current_shift_choice');

            if ($selectedShift) {
                $now = Carbon::now('Asia/Jakarta');
                $currentTuesday = $now
                    ->copy()
                    ->startOfWeek(Carbon::TUESDAY)
                    ->setTime(7, 0, 0);

                if (
                    $now->dayOfWeekIso === Carbon::TUESDAY &&
                    $now->lt($currentTuesday)
                ) {
                    $currentTuesday->subWeek();
                }

                if ($currentTuesday->gt($now)) {
                    $currentTuesday->subWeek();
                }

                switch ($selectedShift) {
                    case 'pagi':
                        $rosterStartDate = $currentTuesday->copy();
                        break;
                    case 'malam':
                        $rosterStartDate = $currentTuesday->copy()->subWeek();
                        break;
                    case 'libur':
                        $rosterStartDate = $currentTuesday->copy()->subWeeks(2);
                        break;
                    default:
                        abort(422, 'Shift roster tidak valid.');
                }

                $updateData['roster_start_date'] = $rosterStartDate->format('Y-m-d');
            } elseif ($request->filled('roster_start_date')) {
                $updateData['roster_start_date'] = Carbon::parse($request->roster_start_date, 'Asia/Jakarta')->format('Y-m-d');
            }
        }

        $user->update($updateData);

        return redirect()
            ->back()
            ->with('success', 'Jadwal kerja berhasil diperbarui.');
    }
}
