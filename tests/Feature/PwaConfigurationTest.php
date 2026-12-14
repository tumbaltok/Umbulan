<?php

namespace Tests\Feature;

use App\Models\User\Gender;
use App\Models\User\Role;
use App\Models\User\Station;
use App\Models\User\User;
use App\Services\PushNotificationService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PwaConfigurationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_pwa_manifest_icons_service_worker_and_offline_fallback_are_valid(): void
    {
        $manifestPath = public_path('manifest.webmanifest');
        $this->assertFileExists($manifestPath);

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $this->assertIsArray($manifest);
        $this->assertSame('/', $manifest['id'] ?? null);
        $this->assertSame('standalone', $manifest['display'] ?? null);
        $this->assertSame('/dashboard?source=pwa', $manifest['start_url'] ?? null);
        $this->assertSame('/', $manifest['scope'] ?? null);
        $this->assertNotEmpty($manifest['theme_color'] ?? null);
        $this->assertNotEmpty($manifest['background_color'] ?? null);
        $this->assertNotEmpty($manifest['icons'] ?? []);

        foreach ($manifest['icons'] as $icon) {
            $relative = ltrim((string) ($icon['src'] ?? ''), '/');
            $this->assertNotSame('', $relative);
            $this->assertFileExists(public_path($relative));
            $this->assertGreaterThan(0, filesize(public_path($relative)));
        }

        $this->assertFileExists(public_path('favicon.ico'));
        $this->assertGreaterThan(0, filesize(public_path('favicon.ico')));
        $this->assertFileExists(public_path('icons/apple-touch-icon.png'));
        $this->assertFileExists(public_path('offline.html'));
        $this->assertFileExists(public_path('pwa-register.js'));

        $swPath = public_path('sw.js');
        $this->assertFileExists($swPath);
        $swContent = (string) file_get_contents($swPath);
        $this->assertStringContainsString('/offline.html', $swContent);
        $this->assertStringContainsString('/manifest.webmanifest', $swContent);
        $this->assertStringContainsString('/build/assets/', $swContent);
        $this->assertStringContainsString("request.mode === 'navigate'", $swContent);
        $this->assertStringContainsString('/^\\/attachments\\//', $swContent);
    }

    public function test_auth_and_dashboard_views_render_pwa_headers_and_scripts(): void
    {
        $loginRes = $this->get(route('login'));
        $loginRes->assertStatus(200);
        $loginRes->assertSee('manifest.webmanifest', false);
        $loginRes->assertSee('pwa-register.js', false);
        $loginRes->assertSee('apple-touch-icon.png', false);
        $loginRes->assertSee('data-pwa-install-btn', false);

        $csp = (string) $loginRes->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("worker-src 'self'", $csp);
        $this->assertStringContainsString("manifest-src 'self'", $csp);

        $registerRes = $this->get(route('register'));
        $registerRes->assertStatus(200);
        $registerRes->assertSee('manifest.webmanifest', false);
        $registerRes->assertSee('pwa-register.js', false);

        $station = Station::firstOrCreate(
            ['kode_stasiun' => 'PWA-01'],
            ['name' => 'Stasiun PWA', 'type' => 'stasiun']
        );
        $gender = Gender::firstOrCreate(['name' => 'Laki-laki']);
        $role = Role::firstOrCreate(['role_name' => 'OPERATIONAL']);

        $user = User::create([
            'nip' => 'PWA-001',
            'name' => 'Pengguna PWA',
            'email' => 'pwa.user@umbulan.site',
            'email_verified_at' => now(),
            'password' => Hash::make('Password123!'),
            'role_id' => $role->id,
            'level' => 3,
            'station_id' => $station->id,
            'gender_id' => $gender->id,
            'signature' => 'signatures/pwa.png',
            'schedule_type' => 'normal',
        ]);
        $user->roles()->sync([$role->id => ['is_primary' => true]]);

        $dashboardRes = $this->actingAs($user)->get(route('dashboard'));
        $dashboardRes->assertStatus(200);
        $dashboardRes->assertSee('manifest.webmanifest', false);
        $dashboardRes->assertSee('pwa-register.js', false);
        $dashboardRes->assertSee('data-pwa-install-btn', false);
        $dashboardRes->assertDontSee('images/favicon.png', false);
    }

    public function test_removed_mobile_api_sanctum_and_dead_routes_are_absent(): void
    {
        $this->assertFalse(Schema::hasTable('user_devices'));
        $this->assertFalse(Schema::hasTable('personal_access_tokens'));
        $this->assertTrue(Schema::hasTable('notifications'));

        $this->assertFalse(Route::has('cuti.viewSurat'));
        $this->assertFalse(Route::has('admin.jobdesk.store'));
        $this->assertFalse(Route::has('api.login'));
        $this->assertFalse(view()->exists('laravel'));
        $this->assertFalse(view()->exists('auth.forgot'));

        $this->get('/api/master-data')->assertStatus(404);
        $this->post('/api/login')->assertStatus(404);
    }

    public function test_web_database_notification_service_works_without_mobile_devices_table(): void
    {
        $station = Station::firstOrCreate(
            ['kode_stasiun' => 'NTF-01'],
            ['name' => 'Stasiun Notif', 'type' => 'stasiun']
        );
        $role = Role::firstOrCreate(['role_name' => 'OPERATIONAL']);

        $user = User::create([
            'nip' => 'NTF-001',
            'name' => 'Penerima Notif',
            'email' => 'notif@umbulan.site',
            'email_verified_at' => now(),
            'password' => Hash::make('Password123!'),
            'role_id' => $role->id,
            'level' => 3,
            'station_id' => $station->id,
            'schedule_type' => 'normal',
        ]);

        $res = app(PushNotificationService::class)->sendToUser(
            $user,
            'Uji Notifikasi Web',
            'Sistem notifikasi database portal tetap berjalan normal.',
            ['module' => 'cuti']
        );

        $this->assertTrue($res['success'] ?? false);
        $this->assertSame('database', $res['channel'] ?? null);
        $this->assertEquals(1, $user->notifications()->count());
    }

    public function test_verification_email_embeds_local_logo_as_inline_cid(): void
    {
        config(['mail.default' => 'array']);

        $user = $this->createEmailTestUser('cid');
        $user->notify(new \Illuminate\Auth\Notifications\VerifyEmail());

        $transport = \Illuminate\Support\Facades\Mail::mailer('array')->getSymfonyTransport();
        $sent = $transport->messages()->first();
        $this->assertNotNull($sent);

        $raw = str_replace("=\r\n", '', $sent->toString());
        $this->assertStringContainsString('Subject: Verifikasi Alamat Email - PT META Adhya Tirta Umbulan', $raw);
        $this->assertStringContainsString('Halo, User Email cid!', $raw);
        $this->assertStringContainsString('Verifikasi Alamat Email', $raw);
        $this->assertStringContainsString('multipart/related', $raw);
        $this->assertStringContainsString('Content-Disposition: inline', $raw);
        $this->assertStringContainsString('Content-ID:', $raw);
        $this->assertStringNotContainsString('/images/iconfav.png"', $raw);
        $this->assertFalse(is_dir(resource_path('views/vendor/mail')));
        $this->assertFalse(is_dir(resource_path('views/vendor/notifications')));
    }

    public function test_verification_email_uses_https_url_without_cid_in_production(): void
    {
        config(['mail.default' => 'array']);
        $originalEnv = $this->app['env'];

        try {
            $this->app['env'] = 'production';
            url()->forceRootUrl('https://karyawan.meta.site');
            url()->forceScheme('https');

            $user = $this->createEmailTestUser('prod');
            $user->notify(new \Illuminate\Auth\Notifications\VerifyEmail());

            $transport = \Illuminate\Support\Facades\Mail::mailer('array')->getSymfonyTransport();
            $sent = $transport->messages()->first();
            $this->assertNotNull($sent);

            $raw = str_replace("=\r\n", '', $sent->toString());
            $this->assertStringNotContainsString('multipart/related', $raw);
            $this->assertStringNotContainsString('Content-Disposition: inline', $raw);
            $this->assertStringContainsString('https://karyawan.meta.site/images/iconfav.png', $raw);
        } finally {
            url()->forceRootUrl(null);
            url()->forceScheme(null);
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_verification_email_still_embeds_cid_in_production_for_local_or_http_url(): void
    {
        config(['mail.default' => 'array']);
        $originalEnv = $this->app['env'];

        try {
            $this->app['env'] = 'production';
            url()->forceRootUrl('http://umbulan.test');
            url()->forceScheme('http');

            $user = $this->createEmailTestUser('prod-http');
            $user->notify(new \Illuminate\Auth\Notifications\VerifyEmail());

            $transport = \Illuminate\Support\Facades\Mail::mailer('array')->getSymfonyTransport();
            $sent = $transport->messages()->first();
            $this->assertNotNull($sent);

            $raw = str_replace("=\r\n", '', $sent->toString());
            $this->assertStringContainsString('multipart/related', $raw);
            $this->assertStringContainsString('Content-Disposition: inline', $raw);
            $this->assertStringContainsString('Content-ID:', $raw);
        } finally {
            url()->forceRootUrl(null);
            url()->forceScheme(null);
            $this->app['env'] = $originalEnv;
        }
    }

    private function createEmailTestUser(string $suffix): User
    {
        $station = Station::firstOrCreate(
            ['kode_stasiun' => 'EML-01'],
            ['name' => 'Stasiun Email', 'type' => 'stasiun']
        );
        $role = Role::firstOrCreate(['role_name' => 'OPERATIONAL']);

        return User::create([
            'nip' => 'EML-' . strtoupper($suffix),
            'name' => 'User Email ' . $suffix,
            'email' => "email.{$suffix}@umbulan.site",
            'password' => Hash::make('Password123!'),
            'role_id' => $role->id,
            'level' => 3,
            'station_id' => $station->id,
            'schedule_type' => 'normal',
        ]);
    }
}
