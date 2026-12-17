<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WargaAkunAdminTest extends TestCase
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

    private function makeWarga(array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => 'Warga Test',
            'phone' => '081234567890',
            'email' => 'warga-'.uniqid('', true).'@example.com',
            'password' => Hash::make('password123'),
            'role' => 'warga',
        ], $overrides));
    }

    public function test_endpoints_menolak_tanpa_token_dan_untuk_warga(): void
    {
        $this->getJson('/api/admin/warga')->assertUnauthorized();

        Sanctum::actingAs($this->makeWarga());

        $this->getJson('/api/admin/warga')->assertForbidden();
    }

    public function test_index_hanya_memuat_warga_mencari_dan_memiliki_meta_paginasi(): void
    {
        $admin = $this->makeAdmin();
        $this->makeWarga([
            'name' => 'Nama Pencarian',
            'phone' => '081111111111',
            'email' => 'nama@test.id',
        ]);
        $this->makeWarga([
            'name' => 'Warga Nomor',
            'phone' => '082222222222',
            'email' => 'nomor@test.id',
        ]);
        for ($i = 0; $i < 14; $i++) {
            $this->makeWarga([
                'name' => 'Warga '.$i,
                'phone' => '083'.str_pad((string) $i, 9, '0', STR_PAD_LEFT),
            ]);
        }

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/warga');
        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonStructure([
                'data' => ['*' => ['id', 'name', 'phone', 'email', 'email_verified', 'created_at']],
                'meta' => ['current_page', 'last_page', 'total'],
            ]);

        $this->assertCount(15, $response->json('data'));
        $this->assertSame(16, $response->json('meta.total'));
        $this->assertSame(2, $response->json('meta.last_page'));
        $this->assertNotContains('Admin Test', collect($response->json('data'))->pluck('name')->all());
        $this->assertArrayNotHasKey('password', $response->json('data.0'));
        $this->assertArrayNotHasKey('remember_token', $response->json('data.0'));
        $this->assertArrayNotHasKey('must_change_password', $response->json('data.0'));

        $response->assertJsonPath('data.0.created_at', now()->format('Y-m-d'));
        $this->getJson('/api/admin/warga?q=Nama%20Pencarian')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Nama Pencarian');
        $this->getJson('/api/admin/warga?q=082222222222')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Warga Nomor');
        $this->getJson('/api/admin/warga?q=nama@test.id')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Nama Pencarian');
    }

    public function test_endpoint_reset_sandi_warga_oleh_admin_sudah_dihapus(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $this->postJson('/api/admin/warga/1/reset-password')->assertNotFound();
        $this->postJson('/api/admin/warga/1/dismiss-reset')->assertNotFound();
    }
}
