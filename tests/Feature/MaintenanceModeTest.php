<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckMaintenanceMode;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MaintenanceModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function makeAdmin(): User
    {
        return User::create([
            'name' => 'Admin Test',
            'email' => 'admin@test.id',
            'password' => Hash::make('password123'),
            'role' => 'admin',
        ]);
    }

    private function makeWarga(): User
    {
        return User::create([
            'name' => 'Warga Test',
            'phone' => '081234567890',
            'password' => Hash::make('password123'),
            'role' => 'warga',
        ]);
    }

    private function enableMaintenance(): void
    {
        Setting::set(CheckMaintenanceMode::SETTING_KEY, '1');
        Cache::forget(CheckMaintenanceMode::CACHE_KEY);
    }

    private function disableMaintenance(): void
    {
        Setting::set(CheckMaintenanceMode::SETTING_KEY, '0');
        Cache::forget(CheckMaintenanceMode::CACHE_KEY);
    }

    // ── Default nonaktif ──

    public function test_default_nonaktif_halaman_utama_200(): void
    {
        $this->get('/')->assertStatus(200);
    }

    // ── Aktif: halaman publik 503 ──

    public function test_aktif_halaman_utama_503(): void
    {
        $this->enableMaintenance();

        $res = $this->get('/');
        $res->assertStatus(503);
        $res->assertJson(['status' => 'error']);
        $res->assertHeader('Retry-After', '600');
    }

    public function test_aktif_api_categories_503(): void
    {
        $this->enableMaintenance();

        $res = $this->getJson('/api/categories');
        $res->assertStatus(503);
        $res->assertJson(['status' => 'error']);
        $res->assertHeader('Retry-After', '600');
    }

    // ── Aktif: path dikecualikan tetap 200 ──

    public function test_aktif_admin_tetap_200(): void
    {
        $this->enableMaintenance();
        $this->get('/up')->assertStatus(200);
    }

    public function test_aktif_login_tetap_200(): void
    {
        $this->enableMaintenance();
        $this->getJson('/api/status')->assertStatus(200);
    }

    public function test_aktif_api_login_tidak_503(): void
    {
        $this->enableMaintenance();
        $res = $this->postJson('/api/login', ['email' => 'x@x.id', 'password' => 'wrong']);
        $this->assertNotEquals(503, $res->status());
    }

    public function test_aktif_api_settings_logo_tidak_503(): void
    {
        $this->enableMaintenance();
        $res = $this->getJson('/api/settings/logo');
        $this->assertNotEquals(503, $res->status());
    }

    // ── Aktif: API publik tamu = 503 JSON ──

    public function test_aktif_api_potensi_tamu_503_json(): void
    {
        $this->enableMaintenance();

        $res = $this->getJson('/api/potensi');
        $res->assertStatus(503);
        $res->assertJson(['status' => 'error']);
        $res->assertHeader('Retry-After', '600');
    }

    // ── Aktif: admin lolos, warga diblokir ──

    public function test_aktif_api_potensi_admin_200(): void
    {
        $admin = $this->makeAdmin();
        $plain = $admin->createToken('t')->plainTextToken;

        $this->enableMaintenance();

        $this->withToken($plain)->getJson('/api/potensi')->assertStatus(200);
    }

    public function test_aktif_api_potensi_warga_503(): void
    {
        $warga = $this->makeWarga();
        $plain = $warga->createToken('t')->plainTextToken;

        $this->enableMaintenance();

        $this->withToken($plain)->getJson('/api/potensi')->assertStatus(503);
    }

    // ── Endpoint maintenance: auth ──

    public function test_maintenance_show_tamu_401(): void
    {
        $this->getJson('/api/admin/maintenance')->assertStatus(401);
    }

    public function test_maintenance_update_tamu_401(): void
    {
        $this->putJson('/api/admin/maintenance', ['enabled' => true])->assertStatus(401);
    }

    public function test_maintenance_show_warga_403(): void
    {
        Sanctum::actingAs($this->makeWarga());
        $this->getJson('/api/admin/maintenance')->assertStatus(403);
    }

    public function test_maintenance_update_warga_403(): void
    {
        Sanctum::actingAs($this->makeWarga());
        $this->putJson('/api/admin/maintenance', ['enabled' => true])->assertStatus(403);
    }

    // ── Endpoint maintenance: fungsi ──

    public function test_put_enabled_true_mengaktifkan(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $res = $this->putJson('/api/admin/maintenance', ['enabled' => true]);
        $res->assertStatus(200)
            ->assertJson(['status' => 'success', 'data' => ['enabled' => true]]);

        $this->assertSame('1', Setting::get(CheckMaintenanceMode::SETTING_KEY));

        // Halaman utama harus 503 sekarang (tanpa token)
        $this->get('/')->assertStatus(503);
    }

    public function test_put_enabled_false_menonaktifkan(): void
    {
        $admin = $this->makeAdmin();
        $plain = $admin->createToken('t')->plainTextToken;

        $this->enableMaintenance();
        $this->get('/')->assertStatus(503);

        $res = $this->withToken($plain)->putJson('/api/admin/maintenance', ['enabled' => false]);
        $res->assertStatus(200)
            ->assertJson(['status' => 'success', 'data' => ['enabled' => false]]);

        $this->get('/')->assertStatus(200);
    }

    public function test_put_tanpa_enabled_422(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $this->putJson('/api/admin/maintenance', [])->assertStatus(422)
            ->assertJsonValidationErrors(['enabled']);
    }

    // ── Token asli: admin lolos saat maintenance aktif ──

    public function test_real_token_admin_get_maintenance_200(): void
    {
        $admin = $this->makeAdmin();
        $plain = $admin->createToken('t')->plainTextToken;

        $this->enableMaintenance();

        $res = $this->withToken($plain)->getJson('/api/admin/maintenance');
        $res->assertStatus(200)
            ->assertJson(['status' => 'success', 'data' => ['enabled' => true]]);
    }

    public function test_real_token_admin_put_maintenance_lalu_beranda_200(): void
    {
        $admin = $this->makeAdmin();
        $plain = $admin->createToken('t')->plainTextToken;

        $this->enableMaintenance();

        $res = $this->withToken($plain)->putJson('/api/admin/maintenance', ['enabled' => false]);
        $res->assertStatus(200)
            ->assertJson(['status' => 'success', 'data' => ['enabled' => false]]);

        // Beranda publik harus kembali 200 setelah maintenance dimatikan
        $this->get('/')->assertStatus(200);
    }

    public function test_real_token_admin_get_potensi_200(): void
    {
        $admin = $this->makeAdmin();
        $plain = $admin->createToken('t')->plainTextToken;

        $this->enableMaintenance();

        $this->withToken($plain)->getJson('/api/potensi')->assertStatus(200);
    }

    public function test_real_token_warga_get_potensi_503(): void
    {
        $warga = $this->makeWarga();
        $plain = $warga->createToken('t')->plainTextToken;

        $this->enableMaintenance();

        $this->withToken($plain)->getJson('/api/potensi')->assertStatus(503);
    }
}
