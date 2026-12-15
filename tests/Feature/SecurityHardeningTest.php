<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Car\PengajuanCar;
use App\Models\Cuti\JenisCuti;
use App\Models\Cuti\PengajuanCuti;
use App\Models\Cuti\SaldoCuti;
use App\Models\Mpr\PengajuanMpr;
use App\Models\SecurityEvent;
use App\Models\User\Gender;
use App\Models\User\Role;
use App\Models\User\Station;
use App\Models\User\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use DatabaseMigrations;

    protected Station $station;
    protected Gender $gender;
    protected Role $adminRole;
    protected Role $staffRole;
    protected User $adminUser;
    protected User $staffUser;
    protected User $otherStaffUser;
    protected JenisCuti $jenisCuti;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->station = Station::firstOrCreate(
            ['kode_stasiun' => 'UMBULAN'],
            ['name' => 'Stasiun Umbulan', 'type' => 'stasiun']
        );

        $this->gender = Gender::firstOrCreate(['name' => 'Laki-laki']);

        $this->adminRole = Role::firstOrCreate(
            ['role_name' => 'GENERAL MANAGER'],
            ['parent_role_id' => null]
        );

        $this->staffRole = Role::firstOrCreate(
            ['role_name' => 'OPERATIONAL'],
            ['parent_role_id' => $this->adminRole->id]
        );

        $this->adminUser = User::create([
            'nip' => 'ADM-001',
            'name' => 'Administrator Sistem',
            'email' => 'admin.sec@example.com',
            'email_verified_at' => now(),
            'password' => Hash::make('Password123!'),
            'role_id' => $this->adminRole->id,
            'level' => 1,
            'station_id' => $this->station->id,
            'gender_id' => $this->gender->id,
            'signature' => 'signatures/admin.png',
            'schedule_type' => 'normal',
            'normal_work_days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'normal_check_in' => '07:00:00',
            'normal_check_out' => '16:00:00',
        ]);
        $this->adminUser->roles()->sync([$this->adminRole->id => ['is_primary' => true]]);

        $this->staffUser = User::create([
            'nip' => 'STF-001',
            'name' => 'Karyawan Biasa',
            'email' => 'staff.sec@example.com',
            'email_verified_at' => now(),
            'password' => Hash::make('Password123!'),
            'role_id' => $this->staffRole->id,
            'level' => 3,
            'station_id' => $this->station->id,
            'gender_id' => $this->gender->id,
            'signature' => 'signatures/staff.png',
            'schedule_type' => 'normal',
            'normal_work_days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'normal_check_in' => '07:00:00',
            'normal_check_out' => '16:00:00',
        ]);
        $this->staffUser->roles()->sync([$this->staffRole->id => ['is_primary' => true]]);

        $this->otherStaffUser = User::create([
            'nip' => 'STF-002',
            'name' => 'Karyawan Lain',
            'email' => 'other.sec@example.com',
            'email_verified_at' => now(),
            'password' => Hash::make('Password123!'),
            'role_id' => $this->staffRole->id,
            'level' => 3,
            'station_id' => $this->station->id,
            'gender_id' => $this->gender->id,
            'signature' => 'signatures/other.png',
            'schedule_type' => 'normal',
        ]);
        $this->otherStaffUser->roles()->sync([$this->staffRole->id => ['is_primary' => true]]);

        $this->jenisCuti = JenisCuti::firstOrCreate(
            ['id' => 4],
            ['kode_cuti' => 'CT', 'name_cuti' => 'Cuti Tahunan', 'kuota_default' => 12]
        );

        SaldoCuti::firstOrCreate(
            ['user_id' => $this->staffUser->id, 'jenis_cuti_id' => $this->jenisCuti->id, 'tahun' => now()->year],
            ['kuota_awal' => 12, 'sisa_saldo' => 12]
        );
    }

    public function test_employee_cannot_bypass_schedule_lock_via_web_schedule_routes(): void
    {
        $responseUpdate = $this->actingAs($this->staffUser)
            ->post(route('user.schedule.update'), [
                'schedule_type' => 'roster',
                'current_shift_choice' => 'pagi',
            ]);

        $responseUpdate->assertStatus(403);
        $this->assertEquals('normal', $this->staffUser->fresh()->schedule_type);

        $responseShift = $this->actingAs($this->staffUser)
            ->post(route('user.schedule.set_initial_shift'), [
                'current_shift_choice' => 'malam',
            ]);

        $responseShift->assertStatus(403);
        $this->assertEquals('normal', $this->staffUser->fresh()->schedule_type);

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'schedule_lock_bypass_attempt',
            'user_id' => $this->staffUser->id,
        ]);
    }

    public function test_admin_can_still_update_schedule_via_web(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->post(route('user.schedule.update'), [
                'schedule_type' => 'roster',
                'current_shift_choice' => 'pagi',
            ]);

        $response->assertRedirect();
        $this->assertEquals('roster', $this->adminUser->fresh()->schedule_type);
    }

    public function test_server_forces_authoritative_car_and_mpr_document_numbers(): void
    {
        $this->actingAs($this->staffUser)
            ->post(route('car.store'), [
                'nomor_car' => '999 / SPOOFED / CAR',
                'alasan_pembelian' => 'Pengadaan Pompa',
                'receiving_account' => '1234567890 BCA',
                'items' => [
                    [
                        'nama_barang' => 'Bearing Pompa',
                        'jumlah' => 2,
                        'satuan' => 'PCS',
                        'estimasi_harga' => 150000,
                        'ongkir' => 10000,
                    ],
                ],
            ])->assertRedirect(route('car.riwayat'));

        $car = PengajuanCar::where('user_id', $this->staffUser->id)->latest('id')->first();
        $this->assertNotNull($car);
        $this->assertNotEquals('999 / SPOOFED / CAR', $car->nomor_car);
        $this->assertStringContainsString('/ META / PAS / CAR /', $car->nomor_car);

        $this->actingAs($this->staffUser)
            ->post(route('mpr.store'), [
                'nomor_mpr' => '888 / FAKE / MPR',
                'priority' => 'Urgent',
                'department' => 'Operation',
                'delivery_point' => 'Site Umbulan',
                'keperluan_urgensi' => 'Penggantian Valve',
                'items' => [
                    [
                        'nama_barang' => 'Gate Valve',
                        'jumlah' => 1,
                        'satuan' => 'UNIT',
                        'estimasi_harga' => 2500000,
                    ],
                ],
            ])->assertRedirect(route('mpr.riwayat'));

        $mpr = PengajuanMpr::where('user_id', $this->staffUser->id)->latest('id')->first();
        $this->assertNotNull($mpr);
        $this->assertNotEquals('888 / FAKE / MPR', $mpr->nomor_mpr);
        $this->assertStringContainsString('/ META / PAS / MPR /', $mpr->nomor_mpr);
    }

    public function test_csv_exports_neutralize_formula_injection(): void
    {
        $evilStaff = User::create([
            'nip' => '=CMD|\'/C calc\'!A0',
            'name' => '+SUM(1+1)',
            'email' => 'evil.csv@example.com',
            'email_verified_at' => now(),
            'password' => Hash::make('Password123!'),
            'role_id' => $this->staffRole->id,
            'level' => 3,
            'station_id' => $this->station->id,
            'gender_id' => $this->gender->id,
            'schedule_type' => 'normal',
        ]);

        PengajuanCuti::create([
            'user_id' => $evilStaff->id,
            'jenis_cuti_id' => $this->jenisCuti->id,
            'tanggal_mulai' => now()->addDays(2)->toDateString(),
            'tanggal_selesai' => now()->addDays(2)->toDateString(),
            'total_hari' => 1,
            'alasan_cuti' => '@SUM(1+1)*cmd',
            'status_tahap_1' => 'pending',
            'status_tahap_2' => 'not_required',
            'status_akhir' => 'pending',
        ]);

        $response = $this->actingAs($this->adminUser)
            ->get(route('admin.record.cuti.export', ['periode' => 'all']));

        $response->assertStatus(200);
        $csv = $response->streamedContent();

        $this->assertStringContainsString("'+SUM(1+1)", $csv);
        $this->assertStringContainsString("'=CMD", $csv);
        $this->assertStringContainsString("'@SUM(1+1)*cmd", $csv);
    }

    public function test_password_change_rotates_remember_token_and_logs_telemetry(): void
    {
        $this->staffUser->forceFill(['remember_token' => 'old-remember-token-value'])->saveQuietly();

        $response = $this->actingAs($this->staffUser)
            ->put(route('account.update'), [
                'name' => $this->staffUser->name,
                'email' => $this->staffUser->email,
                'current_password' => 'Password123!',
                'new_password' => 'NewPassword123!',
                'new_password_confirmation' => 'NewPassword123!',
            ]);

        $response->assertSessionHas('success');
        $this->assertNotEquals('old-remember-token-value', $this->staffUser->fresh()->remember_token);
        $this->assertDatabaseHas('security_events', [
            'event_type' => 'session_tokens_rotated',
            'user_id' => $this->staffUser->id,
        ]);
    }

    public function test_security_headers_are_applied_to_web_and_auth_responses(): void
    {
        $response = $this->get(route('login'));

        $response->assertStatus(200);
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertNotEmpty($response->headers->get('Content-Security-Policy'));
        $this->assertNotEmpty($response->headers->get('Permissions-Policy'));
    }

    public function test_auth_views_do_not_load_tailwindcss_play_cdn(): void
    {
        $response = $this->get(route('login'));
        $response->assertStatus(200);
        $response->assertDontSee('https://cdn.tailwindcss.com', false);

        $registerResponse = $this->get(route('register'));
        $registerResponse->assertStatus(200);
        $registerResponse->assertDontSee('https://cdn.tailwindcss.com', false);
    }

    public function test_password_spraying_across_emails_is_throttled(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->post(route('login.post'), [
                'email' => "spray{$i}@example.com",
                'password' => 'WrongPass123!',
            ]);
        }

        $sprayedResponse = $this->post(route('login.post'), [
            'email' => 'victim@example.com',
            'password' => 'WrongPass123!',
        ]);

        $sprayedResponse->assertSessionHasErrors('email');
        $errors = session('errors')->get('email');
        $this->assertStringContainsString('Terlalu banyak percobaan', implode(' ', $errors));
    }

    public function test_private_attachment_is_stored_on_local_disk_and_protected_from_idor(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $file = UploadedFile::fake()->image('surat_sakit.jpg');
        $workDay = now()->next(\Carbon\Carbon::MONDAY)->toDateString();

        $this->actingAs($this->staffUser)
            ->post(route('cuti.storeWeb'), [
                'jenis_cuti_id' => $this->jenisCuti->id,
                'tanggal_mulai' => $workDay,
                'tanggal_selesai' => $workDay,
                'alasan_cuti' => 'Keperluan pribadi',
                'dokumen_pendukung' => $file,
            ])->assertRedirect(route('cuti.riwayat'));

        $cuti = PengajuanCuti::where('user_id', $this->staffUser->id)->latest('id')->first();
        $this->assertNotNull($cuti);
        $this->assertNotNull($cuti->dokumen_pendukung);

        Storage::disk('local')->assertExists($cuti->dokumen_pendukung);
        Storage::disk('public')->assertMissing($cuti->dokumen_pendukung);

        // Owner dapat mengakses lampiran
        $this->actingAs($this->staffUser)
            ->get(route('attachments.show', ['module' => 'cuti', 'id' => $cuti->id]))
            ->assertStatus(200);

        // Karyawan lain (non-approver) harus ditolak 403 & dicatat ke security_events
        $this->actingAs($this->otherStaffUser)
            ->get(route('attachments.show', ['module' => 'cuti', 'id' => $cuti->id]))
            ->assertStatus(403);

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'idor_attachment_blocked',
            'user_id' => $this->otherStaffUser->id,
        ]);
    }

    public function test_audit_logs_and_siem_security_monitoring_dashboard(): void
    {
        // Trigger audit_log pada Role dan PengajuanCar
        $role = Role::create(['role_name' => 'AUDIT TEST ROLE']);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => Role::class,
            'auditable_id' => $role->id,
            'event' => 'created',
        ]);

        // Karyawan level 3 mencoba akses panel admin -> ditolak dan tercatat di security_events
        $this->actingAs($this->staffUser)
            ->get(route('admin.security.index'))
            ->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('security_events', [
            'event_type' => 'unauthorized_admin_access',
            'user_id' => $this->staffUser->id,
        ]);

        // Admin level 1 dapat membuka halaman Monitoring Keamanan & Audit
        $adminResponse = $this->actingAs($this->adminUser)
            ->get(route('admin.security.index'));

        $adminResponse->assertStatus(200);
        $adminResponse->assertSee('Monitoring Keamanan');
    }

    public function test_admin_mermaid_views_use_strict_security_level(): void
    {
        $resKaryawan = $this->actingAs($this->adminUser)->get(route('admin.karyawan.index'));
        $resKaryawan->assertStatus(200);
        $resKaryawan->assertSee("securityLevel: 'strict'", false);
        $resKaryawan->assertDontSee("securityLevel: 'loose'", false);

        $resRole = $this->actingAs($this->adminUser)->get(route('admin.role.index'));
        $resRole->assertStatus(200);
        $resRole->assertSee("securityLevel: 'strict'", false);
        $resRole->assertDontSee("securityLevel: 'loose'", false);
    }

    public function test_self_registration_blocks_privileged_roles_and_prevents_role_id_one_escalation(): void
    {
        $advisorRole = Role::firstOrCreate(
            ['role_name' => 'EXCECUTIVE ADVISOR'],
            ['parent_role_id' => null]
        );

        $registerPage = $this->get(route('register'));
        $registerPage->assertStatus(200);
        $registerPage->assertDontSee($this->adminRole->role_name);
        $registerPage->assertDontSee($advisorRole->role_name);

        foreach ([$this->adminRole, $advisorRole] as $blockedRole) {
            $email = 'attacker.' . $blockedRole->id . '@example.com';
            $response = $this->post(route('register.post'), [
                'name' => 'Attacker User',
                'email' => $email,
                'gender_id' => $this->gender->id,
                'station_id' => $this->station->id,
                'roles' => [$blockedRole->id],
                'schedule_type' => 'normal',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
            ]);

            $response->assertSessionHasErrors('roles');
            $this->assertNull(User::where('email', $email)->first());
        }

        // Meskipun akun level 3 terlanjur memegang role ID 1, tidak boleh bisa menaikkan level atau auto-approve
        $roleOneStaff = User::create([
            'nip' => 'STF-R1',
            'name' => 'Staff With Role One',
            'email' => 'roleone.staff@example.com',
            'email_verified_at' => now(),
            'password' => Hash::make('Password123!'),
            'role_id' => $this->adminRole->id,
            'level' => 3,
            'station_id' => $this->station->id,
            'gender_id' => $this->gender->id,
            'schedule_type' => 'normal',
        ]);
        $roleOneStaff->roles()->sync([$this->adminRole->id => ['is_primary' => true]]);

        $this->actingAs($roleOneStaff)
            ->put(route('account.update'), [
                'name' => 'Escalation Attempt',
                'email' => $roleOneStaff->email,
                'level' => 1,
            ]);

        $this->assertEquals(3, (int) $roleOneStaff->fresh()->level);

        $route = app(\App\Services\ApprovalRoutingService::class)->resolveApprovalRoute($roleOneStaff->fresh(), 'cuti');
        $this->assertFalse($route['is_auto_approved']);
    }

    public function test_forgot_password_send_otp_ignores_arbitrary_user_id_parameter(): void
    {
        $response = $this->postJson(route('forgot.send_otp'), [
            'user_id' => $this->adminUser->id,
            'channel' => 'email',
        ]);

        $response->assertStatus(200);
        $response->assertJsonMissingPath('target_masked');
        $this->assertNull(session('reset_user_id'));
    }
}
