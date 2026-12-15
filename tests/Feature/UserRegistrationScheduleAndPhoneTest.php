<?php

namespace Tests\Feature;

use App\Models\User\Gender;
use App\Models\User\Role;
use App\Models\User\Station;
use App\Models\User\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

class UserRegistrationScheduleAndPhoneTest extends TestCase
{
    use DatabaseMigrations;

    protected Station $station;
    protected Gender $gender;
    protected Role $role;

    protected function setUp(): void
    {
        parent::setUp();

        $this->station = Station::firstOrCreate(
            ['name' => 'Stasiun Mata Air'],
            ['kode_stasiun' => 'SMA', 'type' => 'stasiun']
        );

        $this->gender = Gender::firstOrCreate(
            ['name' => 'Laki-laki']
        );

        $this->role = Role::firstOrCreate(
            ['role_name' => 'STAF TEKNIK'],
            ['parent_role_id' => null]
        );
    }

    /**
     * Test 0: Halaman register tidak menampilkan input nomor telepon/WhatsApp dan menampilkan opsi jadwal kerja.
     */
    public function test_register_page_displays_schedule_fields_without_phone_number(): void
    {
        $response = $this->get(route('register'));

        $response->assertStatus(200);
        $response->assertDontSee('name="phone_number"', false);
        $response->assertDontSee('Nomor WhatsApp');
        $response->assertSee('type="radio" name="role_id"', false);
        $response->assertSee('id="roleDropdownTrigger"', false);
        $response->assertSee('tabindex="0"', false);
        $response->assertSee('role="combobox"', false);
        $response->assertDontSee('name="roles[]"', false);
        $response->assertSee('object-contain rounded-full', false);
        $response->assertSee('schedule_type');
        $response->assertSee('current_shift_choice');
        $response->assertSee('Pilih Jenis Jadwal Kerja');

        $loginResponse = $this->get(route('login'));
        $loginResponse->assertStatus(200);
        $loginResponse->assertSee('object-contain rounded-full', false);
    }

    /**
     * Test 1: Registrasi mewajibkan pilihan jadwal kerja dan tidak membutuhkan nomor telepon.
     */
    public function test_registration_requires_schedule_type(): void
    {
        $response = $this->post(route('register.post'), [
            'name' => 'Karyawan Baru',
            'email' => 'karyawan.baru@example.com',
            'gender_id' => $this->gender->id,
            'station_id' => $this->station->id,
            'roles' => [$this->role->id],
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            // schedule_type omitted
        ]);

        $response->assertSessionHasErrors(['schedule_type']);
    }

    /**
     * Test 2: Validasi keunikan alamat email saat registrasi.
     */
    public function test_registration_validates_email_uniqueness(): void
    {
        // Setup user dengan email yang sudah terdaftar
        User::create([
            'name' => 'User Lama',
            'email' => 'lama@example.com',
            'password' => bcrypt('Password123!'),
            'role_id' => $this->role->id,
            'station_id' => $this->station->id,
            'gender_id' => $this->gender->id,
            'schedule_type' => 'normal',
        ]);

        // Coba mendaftar dengan email yang sama (duplikat)
        $responseDuplicate = $this->post(route('register.post'), [
            'name' => 'User Kembar',
            'email' => 'lama@example.com',
            'gender_id' => $this->gender->id,
            'station_id' => $this->station->id,
            'roles' => [$this->role->id],
            'schedule_type' => 'normal',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $responseDuplicate->assertSessionHasErrors(['email']);

        // Coba mendaftar dengan format email tidak valid
        $responseInvalid = $this->post(route('register.post'), [
            'name' => 'User Salah',
            'email' => 'bukan-email',
            'gender_id' => $this->gender->id,
            'station_id' => $this->station->id,
            'roles' => [$this->role->id],
            'schedule_type' => 'normal',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $responseInvalid->assertSessionHasErrors(['email']);
    }

    /**
     * Test 3: Pendaftaran sukses dengan Jadwal Normal (Senin - Jumat).
     */
    public function test_successful_registration_with_normal_schedule(): void
    {
        $response = $this->post(route('register.post'), [
            'name' => 'Budi Reguler',
            'email' => 'budi.reguler@example.com',
            'gender_id' => $this->gender->id,
            'station_id' => $this->station->id,
            'roles' => [$this->role->id],
            'schedule_type' => 'normal',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertRedirect(route('login'));

        $user = User::where('email', 'budi.reguler@example.com')->first();
        $this->assertNotNull($user);
        $this->assertEquals('normal', $user->schedule_type);
        $this->assertEquals(['Mon', 'Tue', 'Wed', 'Thu', 'Fri'], $user->normal_work_days);
        $this->assertEquals('07:00:00', $user->normal_check_in);
        $this->assertEquals('16:00:00', $user->normal_check_out);
        $this->assertNull($user->roster_start_date);
    }

    /**
     * Test 4: Pendaftaran menolak tipe jadwal reguler_6_hari (sudah dihapus dari sistem).
     */
    public function test_registration_rejects_reguler_6_hari_schedule(): void
    {
        $response = $this->post(route('register.post'), [
            'name' => 'Siti Enam Hari',
            'email' => 'siti.6hari@example.com',
            'gender_id' => $this->gender->id,
            'station_id' => $this->station->id,
            'roles' => [$this->role->id],
            'schedule_type' => 'reguler_6_hari',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertSessionHasErrors(['schedule_type']);
        $this->assertNull(User::where('email', 'siti.6hari@example.com')->first());
    }

    /**
     * Test 5: Pendaftaran sukses dengan Jadwal Roster dan Shift Pilihan.
     */
    public function test_successful_registration_with_roster_schedule(): void
    {
        $response = $this->post(route('register.post'), [
            'name' => 'Agus Roster',
            'email' => 'agus.roster@example.com',
            'gender_id' => $this->gender->id,
            'station_id' => $this->station->id,
            'roles' => [$this->role->id],
            'schedule_type' => 'roster',
            'current_shift_choice' => 'pagi',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertRedirect(route('login'));

        $user = User::where('email', 'agus.roster@example.com')->first();
        $this->assertNotNull($user);
        $this->assertEquals('roster', $user->schedule_type);
        $this->assertNull($user->normal_work_days);
        $this->assertNull($user->normal_check_in);
        $this->assertNull($user->normal_check_out);
        $this->assertNotNull($user->roster_start_date);
    }

    /**
     * Test 6: Pendaftaran wajib tepat 1 jabatan dan menolak pemilihan lebih dari 1 role di backend.
     */
    public function test_registration_enforces_single_role_only_on_backend(): void
    {
        $secondRole = Role::firstOrCreate(
            ['role_name' => 'STAF OPERASI'],
            ['parent_role_id' => null]
        );

        // 1. Menolak array roles dengan > 1 jabatan
        $multiArrayResponse = $this->post(route('register.post'), [
            'name' => 'Multi Role User',
            'email' => 'multi.array@example.com',
            'gender_id' => $this->gender->id,
            'station_id' => $this->station->id,
            'roles' => [$this->role->id, $secondRole->id],
            'schedule_type' => 'normal',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);
        $multiArrayResponse->assertSessionHasErrors(['roles']);
        $this->assertNull(User::where('email', 'multi.array@example.com')->first());

        // 2. Menolak kombinasi role_id + roles yang menghasilkan 2 jabatan berbeda
        $mixedRoleResponse = $this->post(route('register.post'), [
            'name' => 'Mixed Role User',
            'email' => 'mixed.role@example.com',
            'gender_id' => $this->gender->id,
            'station_id' => $this->station->id,
            'role_id' => $this->role->id,
            'roles' => [$secondRole->id],
            'schedule_type' => 'normal',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);
        $mixedRoleResponse->assertSessionHasErrors(['roles']);
        $this->assertNull(User::where('email', 'mixed.role@example.com')->first());

        // 3. Sukses jika memilih tepat 1 jabatan via role_id (format form radio terbaru)
        $singleResponse = $this->post(route('register.post'), [
            'name' => 'Single Role User',
            'email' => 'single.role@example.com',
            'gender_id' => $this->gender->id,
            'station_id' => $this->station->id,
            'role_id' => $this->role->id,
            'schedule_type' => 'normal',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);
        $singleResponse->assertRedirect(route('login'));

        $created = User::where('email', 'single.role@example.com')->first();
        $this->assertNotNull($created);
        $this->assertEquals($this->role->id, (int) $created->role_id);
        $this->assertEquals(1, $created->roles()->count());
    }
}
