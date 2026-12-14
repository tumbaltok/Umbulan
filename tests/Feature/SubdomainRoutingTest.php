<?php

namespace Tests\Feature;

use App\Models\User\Station;
use App\Models\User\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

class SubdomainRoutingTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.portal_domain' => 'portal.example.com',
            'app.portal_subdomain_mode' => 'auto',
        ]);
    }

    public function test_non_portal_apex_hosts_redirect_all_web_paths_including_root_to_portal_domain(): void
    {
        $this->get('https://example.com/')
            ->assertStatus(302)
            ->assertRedirect('https://portal.example.com/');

        $this->get('https://example.com/login')
            ->assertStatus(302)
            ->assertRedirect('https://portal.example.com/login');

        $this->get('https://example.com/register')
            ->assertStatus(302)
            ->assertRedirect('https://portal.example.com/register');

        $this->get('https://www.example.com/dashboard')
            ->assertStatus(302)
            ->assertRedirect('https://portal.example.com/dashboard');
    }

    public function test_strict_mode_redirects_unknown_non_portal_hosts_to_configured_portal_domain(): void
    {
        config(['app.portal_subdomain_mode' => 'strict']);

        $this->get('https://unauthorized.test/')
            ->assertStatus(302)
            ->assertRedirect('https://portal.example.com/');

        $this->get('https://karyawan.unauthorized.test/cuti/riwayat')
            ->assertStatus(302)
            ->assertRedirect('https://portal.example.com/cuti/riwayat');
    }

    public function test_landing_welcome_view_is_removed_from_portal_project(): void
    {
        $this->assertFalse(view()->exists('welcome'));
    }

    public function test_portal_subdomain_serves_auth_and_redirects_root_appropriately(): void
    {
        // Tamu mengakses root portal -> diarahkan ke login
        $this->get('https://portal.example.com/')
            ->assertStatus(302)
            ->assertRedirect(route('login'));

        $this->get('https://portal.example.com/login')
            ->assertStatus(200);

        $this->get('https://portal.example.com/register')
            ->assertStatus(200);

        $station = Station::firstOrCreate(
            ['kode_stasiun' => 'SUB-01'],
            [
                'name' => 'Stasiun Subdomain',
                'type' => 'stasiun',
            ]
        );

        $user = User::create([
            'name' => 'Staff Subdomain',
            'email' => 'staff@example.com',
            'password' => bcrypt('Password123!'),
            'station_id' => $station->id,
            'gender' => 'Laki-laki',
            'gender_id' => 1,
            'schedule_type' => 'normal',
            'email_verified_at' => now(),
        ]);

        // Karyawan yang sudah login mengakses root portal -> masuk dashboard
        $this->actingAs($user)
            ->get('https://portal.example.com/')
            ->assertStatus(302)
            ->assertRedirect(route('dashboard'));
    }
}
