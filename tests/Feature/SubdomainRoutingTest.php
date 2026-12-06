<?php

namespace Tests\Feature;

use App\Models\User\Station;
use App\Models\User\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

class SubdomainRoutingTest extends TestCase
{
    use DatabaseMigrations;

    public function test_non_portal_umbulan_hosts_redirect_all_web_paths_including_root_to_karyawan_subdomain(): void
    {
        $this->get('https://umbulan.site/')
            ->assertStatus(302)
            ->assertRedirect('https://karyawan.umbulan.site/');

        $this->get('https://umbulan.site/login')
            ->assertStatus(302)
            ->assertRedirect('https://karyawan.umbulan.site/login');

        $this->get('https://umbulan.site/register')
            ->assertStatus(302)
            ->assertRedirect('https://karyawan.umbulan.site/register');

        $this->get('https://www.umbulan.site/dashboard')
            ->assertStatus(302)
            ->assertRedirect('https://karyawan.umbulan.site/dashboard');
    }

    public function test_strict_mode_redirects_unknown_non_portal_hosts_to_configured_portal_domain(): void
    {
        config(['app.portal_subdomain_mode' => 'strict']);

        $this->get('https://example.com/')
            ->assertStatus(302)
            ->assertRedirect('https://karyawan.umbulan.site/');

        $this->get('https://example.com/cuti/riwayat')
            ->assertStatus(302)
            ->assertRedirect('https://karyawan.umbulan.site/cuti/riwayat');
    }

    public function test_landing_welcome_view_is_removed_from_portal_project(): void
    {
        $this->assertFalse(view()->exists('welcome'));
    }

    public function test_karyawan_subdomain_serves_auth_and_redirects_root_appropriately(): void
    {
        // Tamu mengakses root karyawan.umbulan.site -> diarahkan ke login
        $this->get('https://karyawan.umbulan.site/')
            ->assertStatus(302)
            ->assertRedirect(route('login'));

        $this->get('https://karyawan.umbulan.site/login')
            ->assertStatus(200);

        $this->get('https://karyawan.umbulan.site/register')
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
            'email' => 'staff@umbulan.site',
            'password' => bcrypt('Password123!'),
            'station_id' => $station->id,
            'gender' => 'Laki-laki',
            'gender_id' => 1,
            'schedule_type' => 'normal',
            'email_verified_at' => now(),
        ]);

        // Karyawan yang sudah login mengakses root karyawan.umbulan.site -> masuk dashboard
        $this->actingAs($user)
            ->get('https://karyawan.umbulan.site/')
            ->assertStatus(302)
            ->assertRedirect(route('dashboard'));
    }

    public function test_api_routes_are_not_redirected_by_subdomain_middleware(): void
    {
        $this->getJson('https://umbulan.site/api/master-data')
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $this->getJson('https://karyawan.umbulan.site/api/master-data')
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');
    }
}
