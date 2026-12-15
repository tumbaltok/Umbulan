<?php

namespace Tests\Feature;

use App\Models\Car\PengajuanCar;
use App\Models\Cuti\JenisCuti;
use App\Models\Cuti\PengajuanCuti;
use App\Models\Cuti\SaldoCuti;
use App\Models\Mpr\PengajuanMpr;
use App\Models\User\Gender;
use App\Models\User\PushSubscription;
use App\Models\User\Role;
use App\Models\User\Station;
use App\Models\User\User;
use App\Services\WebPushService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MobilePwaAndNotificationsTest extends TestCase
{
    use DatabaseMigrations;

    protected Station $station;
    protected Gender $gender;
    protected Role $roleManager;
    protected Role $roleSpv;
    protected Role $roleStaff;
    protected User $manager;
    protected User $spv;
    protected User $staff;
    protected User $peer;
    protected JenisCuti $jenisCuti;

    protected function setUp(): void
    {
        parent::setUp();

        $this->station = Station::firstOrCreate(
            ['kode_stasiun' => 'UJI-01'],
            ['name' => 'Stasiun Uji PWA', 'type' => 'stasiun']
        );
        $this->gender = Gender::firstOrCreate(['name' => 'Laki-laki']);

        $this->roleManager = Role::firstOrCreate(['role_name' => 'MANAGER UJI'], [
            'parent_role_id' => null,
            'approval_rules' => null,
        ]);

        $this->roleSpv = Role::firstOrCreate(['role_name' => 'SUPERVISOR UJI'], [
            'parent_role_id' => $this->roleManager->id,
            'approval_rules' => null,
        ]);

        $this->roleStaff = Role::firstOrCreate(['role_name' => 'STAFF UJI'], [
            'parent_role_id' => $this->roleSpv->id,
            'approval_rules' => [
                'cuti' => [
                    'levels' => 1,
                    'approver_1_role_id' => $this->roleSpv->id,
                ],
                'car' => [
                    'levels' => 2,
                    'approver_1_role_id' => $this->roleSpv->id,
                    'approver_2_role_id' => $this->roleManager->id,
                ],
                'mpr' => [
                    'levels' => 1,
                    'approver_1_role_id' => $this->roleSpv->id,
                ],
            ],
        ]);

        $this->jenisCuti = JenisCuti::firstOrCreate(
            ['kode_cuti' => 'CT'],
            ['nama_cuti' => 'Cuti Tahunan', 'kuota_default' => 12]
        );

        $this->manager = User::create([
            'nip' => 'MGR-900',
            'name' => 'Manager Uji',
            'email' => 'manager.uji@example.com',
            'email_verified_at' => now(),
            'password' => bcrypt('Password123!'),
            'role_id' => $this->roleManager->id,
            'level' => 2,
            'station_id' => $this->station->id,
            'gender_id' => $this->gender->id,
            'signature' => 'signatures/mgr.png',
            'schedule_type' => 'normal',
        ]);
        $this->manager->roles()->sync([$this->roleManager->id => ['is_primary' => true]]);

        $this->spv = User::create([
            'nip' => 'SPV-900',
            'name' => 'Supervisor Uji',
            'email' => 'spv.uji@example.com',
            'email_verified_at' => now(),
            'password' => bcrypt('Password123!'),
            'role_id' => $this->roleSpv->id,
            'level' => 2,
            'station_id' => $this->station->id,
            'gender_id' => $this->gender->id,
            'signature' => 'signatures/spv.png',
            'schedule_type' => 'normal',
        ]);
        $this->spv->roles()->sync([$this->roleSpv->id => ['is_primary' => true]]);

        $this->staff = User::create([
            'nip' => 'STF-901',
            'name' => 'Staff Pemohon',
            'email' => 'staff.pemohon@example.com',
            'email_verified_at' => now(),
            'password' => bcrypt('Password123!'),
            'role_id' => $this->roleStaff->id,
            'level' => 3,
            'station_id' => $this->station->id,
            'gender_id' => $this->gender->id,
            'signature' => 'signatures/staff.png',
            'schedule_type' => 'normal',
        ]);
        $this->staff->roles()->sync([$this->roleStaff->id => ['is_primary' => true]]);

        SaldoCuti::updateOrCreate(
            ['user_id' => $this->staff->id, 'jenis_cuti_id' => $this->jenisCuti->id, 'tahun' => now()->year],
            ['kuota_awal' => 12, 'sisa_saldo' => 12]
        );

        $this->peer = User::create([
            'nip' => 'STF-902',
            'name' => 'Rekan Sejawat',
            'email' => 'peer.uji@example.com',
            'email_verified_at' => now(),
            'password' => bcrypt('Password123!'),
            'role_id' => $this->roleStaff->id,
            'level' => 3,
            'station_id' => $this->station->id,
            'gender_id' => $this->gender->id,
            'signature' => 'signatures/peer.png',
            'schedule_type' => 'normal',
        ]);
        $this->peer->roles()->sync([$this->roleStaff->id => ['is_primary' => true]]);
    }

    public function test_account_photo_and_signature_save_redirects_cleanly_without_reopening_modal(): void
    {
        Storage::fake('public');

        $this->staff->update(['signature' => null]);

        $response = $this->actingAs($this->staff)
            ->from('/profile?signature_required=1')
            ->put(route('account.update'), [
                'name' => $this->staff->name,
                'email' => $this->staff->email,
                'signature' => UploadedFile::fake()->image('ttd.png', 160, 80),
            ]);

        $response->assertRedirect(route('account.index'));
        $response->assertSessionHas('success');
        $this->assertNotNull($this->staff->fresh()->signature);

        $photoRes = $this->actingAs($this->staff->fresh())
            ->from(route('account.index'))
            ->put(route('account.update'), [
                'name' => $this->staff->name,
                'email' => $this->staff->email,
                'profile_photo' => UploadedFile::fake()->image('avatar.jpg', 200, 200),
            ]);

        $photoRes->assertRedirect(route('account.index'));
        $photoRes->assertSessionHas('success');
        $this->assertNotNull($this->staff->fresh()->profile_photo);

        $pageRes = $this->actingAs($this->staff->fresh())->get(route('account.index'));
        $pageRes->assertStatus(200);
        $pageRes->assertSee('data-has-signature="true"', false);
        $pageRes->assertSee('turbo:submit-start', false);
        $pageRes->assertSee('hidePhotoModal', false);
        $pageRes->assertSee('hideSigModal', false);
    }

    public function test_sidebar_and_bottom_nav_show_live_pending_badges_for_authorized_approver(): void
    {
        PengajuanCuti::create([
            'user_id' => $this->staff->id,
            'jenis_cuti_id' => $this->jenisCuti->id,
            'tanggal_mulai' => now()->addDays(3),
            'tanggal_selesai' => now()->addDays(4),
            'total_hari' => 2,
            'alasan_cuti' => 'Urusan keluarga',
            'status_tahap_1' => 'pending',
            'status_tahap_2' => 'not_required',
            'status_akhir' => 'pending',
        ]);

        PengajuanCar::create([
            'user_id' => $this->staff->id,
            'no_car' => 'CAR-TEST-001',
            'tanggal_pengajuan' => now(),
            'total_keseluruhan' => 150000,
            'status_tahap_1' => 'pending',
            'status_tahap_2' => 'pending',
            'status_akhir' => 'pending',
        ]);

        PengajuanMpr::create([
            'user_id' => $this->staff->id,
            'no_mpr' => 'MPR-TEST-001',
            'tanggal_mpr' => now(),
            'status_tahap_1' => 'pending',
            'status_tahap_2' => 'not_required',
            'status_akhir' => 'pending',
        ]);

        // Approver melihat badge live persetujuan Cuti, CAR, dan MPR tanpa variabel sisa yang salah
        $spvDashboard = $this->actingAs($this->spv)->get(route('dashboard'));
        $spvDashboard->assertStatus(200);
        $spvDashboard->assertDontSee('jumlahSaranCuti', false);
        $spvDashboard->assertDontSee('jumlahSaranCar', false);
        $spvDashboard->assertDontSee('jumlahSaranMpr', false);
        $spvDashboard->assertSee('Persetujuan Cuti', false);
        $spvDashboard->assertSee('Persetujuan CAR', false);
        $spvDashboard->assertSee('Persetujuan MPR', false);
        $spvDashboard->assertSee('Cuti (1)', false);
        $spvDashboard->assertSee('CAR (1)', false);
        $spvDashboard->assertSee('MPR (1)', false);
        $spvDashboard->assertSee('id="pwaMobileBottomNav"', false);
        $spvDashboard->assertSee('@media (display-mode: standalone) and (max-width: 767px)', false);

        // Staff pemohon tidak boleh melihat menu persetujuan atasan
        $staffDashboard = $this->actingAs($this->staff)->get(route('dashboard'));
        $staffDashboard->assertStatus(200);
        $staffDashboard->assertDontSee('/admin/persetujuan/cuti', false);
        $staffDashboard->assertDontSee('/admin/persetujuan/car', false);
        $staffDashboard->assertDontSee('/admin/persetujuan/mpr', false);
    }

    public function test_submission_and_approval_flow_dispatches_database_and_web_push_to_target_users(): void
    {
        Http::fake([
            'https://fcm.googleapis.com/*' => Http::response('', 201),
            'https://updates.push.services.mozilla.com/*' => Http::response('', 201),
        ]);

        $webPush = app(WebPushService::class);
        $spvKeys = $webPush->generateVapidKeys();
        $staffKeys = $webPush->generateVapidKeys();
        $peerKeys = $webPush->generateVapidKeys();

        $spvEndpoint = 'https://fcm.googleapis.com/fcm/send/spv-device-001';
        $staffEndpoint = 'https://updates.push.services.mozilla.com/wpush/v2/staff-device-001';
        $peerEndpoint = 'https://fcm.googleapis.com/fcm/send/peer-device-999';

        PushSubscription::create([
            'user_id' => $this->spv->id,
            'endpoint' => $spvEndpoint,
            'endpoint_hash' => hash('sha256', $spvEndpoint),
            'public_key' => $spvKeys['publicKey'],
            'auth_token' => $webPush->base64UrlEncode(random_bytes(16)),
            'is_standalone' => true,
        ]);

        PushSubscription::create([
            'user_id' => $this->staff->id,
            'endpoint' => $staffEndpoint,
            'endpoint_hash' => hash('sha256', $staffEndpoint),
            'public_key' => $staffKeys['publicKey'],
            'auth_token' => $webPush->base64UrlEncode(random_bytes(16)),
            'is_standalone' => true,
        ]);

        PushSubscription::create([
            'user_id' => $this->peer->id,
            'endpoint' => $peerEndpoint,
            'endpoint_hash' => hash('sha256', $peerEndpoint),
            'public_key' => $peerKeys['publicKey'],
            'auth_token' => $webPush->base64UrlEncode(random_bytes(16)),
            'is_standalone' => true,
        ]);

        // 1. Staff mengajukan cuti -> hanya SPV (approver yang dituju) yang mendapat notifikasi & Web Push
        $submitRes = $this->actingAs($this->staff)->post(route('cuti.storeWeb'), [
            'jenis_cuti_id' => $this->jenisCuti->id,
            'tanggal_mulai' => now()->addDays(5)->format('Y-m-d'),
            'tanggal_selesai' => now()->addDays(6)->format('Y-m-d'),
            'alasan_cuti' => 'Keperluan keluarga mendesak',
        ]);
        $submitRes->assertRedirect(route('cuti.riwayat'));

        $this->assertEquals(1, $this->spv->fresh()->unreadNotifications()->count());
        $this->assertEquals(0, $this->staff->fresh()->unreadNotifications()->count());
        $this->assertEquals(0, $this->peer->fresh()->unreadNotifications()->count());

        Http::assertSent(function ($request) use ($spvEndpoint) {
            return $request->url() === $spvEndpoint
                && str_starts_with($request->header('Authorization')[0] ?? '', 'vapid t=')
                && ($request->header('Content-Encoding')[0] ?? '') === 'aes128gcm';
        });
        Http::assertNotSent(fn ($request) => $request->url() === $peerEndpoint);

        // 2. SPV menyetujui pengajuan cuti -> pemohon mendapat notifikasi hasil & Web Push ke ponsel
        $cuti = PengajuanCuti::where('user_id', $this->staff->id)->firstOrFail();

        $approveRes = $this->actingAs($this->spv)
            ->from('/admin/persetujuan/cuti')
            ->post(route('admin.persetujuan.cuti.proses', $cuti->id), [
                'tindakan' => 'approved',
            ]);
        $approveRes->assertSessionHas('success');

        $this->assertEquals(1, $this->staff->fresh()->unreadNotifications()->count());
        $staffNotif = $this->staff->fresh()->notifications()->first();
        $this->assertSame('cuti', $staffNotif->data['meta']['module'] ?? null);
        $this->assertSame('approved', $staffNotif->data['meta']['status'] ?? null);

        Http::assertSent(fn ($request) => $request->url() === $staffEndpoint);
    }

    public function test_push_subscription_endpoints_ssrf_guard_and_gone_cleanup(): void
    {
        $webPush = app(WebPushService::class);
        $keys = $webPush->generateVapidKeys();
        $auth = $webPush->base64UrlEncode(random_bytes(16));

        $vapidRes = $this->actingAs($this->staff)->getJson(route('notifications.vapid_key'));
        $vapidRes->assertStatus(200)->assertJsonStructure(['publicKey']);

        // Tolak endpoint tidak aman (HTTP / localhost)
        $this->actingAs($this->staff)
            ->postJson(route('notifications.push_subscribe'), [
                'endpoint' => 'http://127.0.0.1:8080/push',
                'keys' => ['p256dh' => $keys['publicKey'], 'auth' => $auth],
            ])
            ->assertStatus(422);

        $validEndpoint = 'https://fcm.googleapis.com/fcm/send/valid-sub-001';
        $this->actingAs($this->staff)
            ->postJson(route('notifications.push_subscribe'), [
                'endpoint' => $validEndpoint,
                'keys' => ['p256dh' => $keys['publicKey'], 'auth' => $auth],
                'contentEncoding' => 'aes128gcm',
                'is_standalone' => true,
            ])
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $this->staff->id,
            'endpoint_hash' => hash('sha256', $validEndpoint),
            'is_standalone' => 1,
        ]);

        // Simulasikan gateway membalas 410 Gone -> subscription basi otomatis dihapus
        Http::fake([
            'https://fcm.googleapis.com/*' => Http::response('', 410),
        ]);

        $sent = $webPush->sendToUser($this->staff->fresh(), 'Tes Push', 'Isi notifikasi uji', ['module' => 'car', 'status' => 'rejected']);
        $this->assertSame(0, $sent);
        $this->assertDatabaseMissing('push_subscriptions', [
            'endpoint_hash' => hash('sha256', $validEndpoint),
        ]);

        // Feed & mark read endpoints
        $feedRes = $this->actingAs($this->staff)->getJson(route('notifications.feed'));
        $feedRes->assertStatus(200)->assertJsonStructure(['unread_count', 'pending_counts', 'items']);

        $this->actingAs($this->staff)
            ->postJson(route('notifications.read_all'))
            ->assertStatus(200)
            ->assertJson(['success' => true, 'unread_count' => 0]);
    }

    public function test_service_worker_and_pwa_script_include_push_and_standalone_handlers(): void
    {
        $sw = (string) file_get_contents(public_path('sw.js'));
        $this->assertStringContainsString("addEventListener('push'", $sw);
        $this->assertStringContainsString("addEventListener('notificationclick'", $sw);

        $pwaJs = (string) file_get_contents(public_path('pwa-register.js'));
        $this->assertStringContainsString('pwa-standalone-mobile', $pwaJs);
        $this->assertStringContainsString('/notifications/vapid-public-key', $pwaJs);
        $this->assertStringContainsString('/notifications/push-subscribe', $pwaJs);
    }
}
