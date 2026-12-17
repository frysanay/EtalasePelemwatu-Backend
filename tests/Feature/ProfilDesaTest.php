<?php

namespace Tests\Feature;

use App\Http\Controllers\API\ProfilDesaController;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfilDesaTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_profil_desa_get_unauthenticated_returns_401(): void
    {
        $this->getJson('/api/admin/profil-desa')->assertStatus(401);
    }

    public function test_profil_desa_get_warga_returns_403(): void
    {
        Sanctum::actingAs($this->makeWarga());

        $this->getJson('/api/admin/profil-desa')
            ->assertStatus(403)
            ->assertJson(['status' => 'error', 'message' => 'Akses ditolak.']);
    }

    public function test_profil_desa_get_admin_returns_defaults_when_empty(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $res = $this->getJson('/api/admin/profil-desa');
        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => ProfilDesaController::DEFAULTS,
            ]);

        $this->assertArrayNotHasKey('desa_whatsapp', $res->json('data'));
    }

    public function test_public_profil_desa_endpoint_returns_defaults_without_whatsapp(): void
    {
        Cache::forget('profil_desa_settings_v2');

        $res = $this->getJson('/api/profil-desa')->assertOk();
        $res->assertJsonPath('status', 'success')
            ->assertJsonPath('data.email', 'desapelemwatu12@gmail.com')
            ->assertJsonPath('data.instagram', 'pemdes_pelemwatu');

        $this->assertArrayNotHasKey('whatsapp', $res->json('data'));
    }

    public function test_profil_desa_put_unauthenticated_returns_401(): void
    {
        $this->putJson('/api/admin/profil-desa', ['desa_alamat' => 'Alamat Baru'])->assertStatus(401);
    }

    public function test_profil_desa_put_warga_returns_403(): void
    {
        Sanctum::actingAs($this->makeWarga());

        $this->putJson('/api/admin/profil-desa', ['desa_alamat' => 'Alamat Baru'])
            ->assertStatus(403)
            ->assertJson(['status' => 'error', 'message' => 'Akses ditolak.']);
    }

    public function test_profil_desa_put_admin_updates_and_normalizes_instagram(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $res = $this->putJson('/api/admin/profil-desa', [
            'desa_alamat' => 'Jl. Veteran Baru No. 10, Pelemwatu',
            'desa_kode_pos' => '61174',
            'desa_telepon' => '031-7991234',
            'desa_email' => 'kantor@pelemwatu.desa.id',
            'desa_kepala' => 'Bapak Kepala Desa',
            'desa_jam_operasional' => 'Senin – Sabtu, 08.00 – 15.00 WIB',
            'desa_instagram' => '@pelemwatu_asri',
            'desa_jumlah_kk' => 750,
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'message' => 'Profil desa berhasil diperbarui.',
                'data' => [
                    'desa_alamat' => 'Jl. Veteran Baru No. 10, Pelemwatu',
                    'desa_kode_pos' => '61174',
                    'desa_telepon' => '031-7991234',
                    'desa_email' => 'kantor@pelemwatu.desa.id',
                    'desa_kepala' => 'Bapak Kepala Desa',
                    'desa_jam_operasional' => 'Senin – Sabtu, 08.00 – 15.00 WIB',
                    'desa_instagram' => 'pelemwatu_asri',
                    'desa_jumlah_kk' => 750,
                ],
            ]);

        $this->assertArrayNotHasKey('desa_whatsapp', $res->json('data'));
        $this->assertNull(Setting::get('desa_whatsapp'));
        $this->assertEquals('pelemwatu_asri', Setting::get('desa_instagram'));
        $this->assertEquals('750', (string) Setting::get('desa_jumlah_kk'));
    }

    public function test_validation_errors_for_invalid_data(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $this->putJson('/api/admin/profil-desa', ['desa_email' => 'bukan-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['desa_email']);

        $this->putJson('/api/admin/profil-desa', ['desa_kode_pos' => '123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['desa_kode_pos']);

        $this->putJson('/api/admin/profil-desa', ['desa_whatsapp' => '081234567890'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['desa_whatsapp']);

        $this->putJson('/api/admin/profil-desa', ['desa_instagram' => 'username dengan spasi!'])
            ->assertStatus(422);

        $this->putJson('/api/admin/profil-desa', ['desa_jumlah_kk' => -5])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['desa_jumlah_kk']);
    }

    public function test_html_and_xss_tags_are_rejected(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $this->putJson('/api/admin/profil-desa', [
            'desa_alamat' => '<script>alert("xss")</script>Jl. Pelemwatu',
        ])->assertStatus(422)
            ->assertJson(['status' => 'error', 'message' => 'Input tidak boleh mengandung tag HTML.']);
    }

    public function test_empty_values_revert_to_defaults(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $this->putJson('/api/admin/profil-desa', [
            'desa_alamat' => 'Alamat Sementara',
            'desa_email' => 'sementara@pelemwatu.id',
            'desa_instagram' => 'sementara_pelemwatu',
        ])->assertStatus(200);

        $res = $this->putJson('/api/admin/profil-desa', [
            'desa_alamat' => '',
            'desa_email' => '',
            'desa_instagram' => '',
        ])->assertStatus(200);

        $this->assertNull(Setting::get('desa_alamat'));
        $this->assertEquals(ProfilDesaController::DEFAULTS['desa_alamat'], $res->json('data.desa_alamat'));

        $this->getJson('/api/profil-desa')
            ->assertOk()
            ->assertJsonPath('data.alamat', ProfilDesaController::DEFAULTS['desa_alamat']);
    }

    public function test_cache_otomatis_dibersihkan_saat_put_kedua_langsung_tampil_nilai_baru(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $this->putJson('/api/admin/profil-desa', ['desa_kepala' => 'Kepala Versi Pertama'])->assertOk();
        $this->getJson('/api/profil-desa')->assertOk()->assertJsonPath('data.kepala', 'Kepala Versi Pertama');

        $this->putJson('/api/admin/profil-desa', ['desa_kepala' => 'Kepala Versi Kedua'])->assertOk();
        $this->getJson('/api/profil-desa')->assertOk()->assertJsonPath('data.kepala', 'Kepala Versi Kedua');
    }

    public function test_public_endpoint_handles_legacy_partial_cache_format(): void
    {
        Cache::put('profil_desa_settings_v2', [
            'alamat' => 'Jl. Arsip Lama No. 99, Pelemwatu',
            'telepon' => '031-7991111',
        ], 600);

        $this->getJson('/api/profil-desa')
            ->assertOk()
            ->assertJsonPath('data.alamat', 'Jl. Arsip Lama No. 99, Pelemwatu')
            ->assertJsonPath('data.hero_deskripsi', ProfilDesaController::DEFAULTS['desa_hero_deskripsi'])
            ->assertJsonPath('data.footer_deskripsi', ProfilDesaController::DEFAULTS['desa_footer_deskripsi']);
    }
}
