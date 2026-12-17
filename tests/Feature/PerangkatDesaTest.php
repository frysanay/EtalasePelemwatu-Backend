<?php

namespace Tests\Feature;

use App\Models\PerangkatDesa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerangkatDesaTest extends TestCase
{
    use RefreshDatabase;

    private array $createdFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_dir(public_path('uploads'))) {
            mkdir(public_path('uploads'), 0755, true);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $path) {
            if (file_exists($path)) {
                @unlink($path);
            }
        }
        parent::tearDown();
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

    private function trackFile(?string $path): void
    {
        if ($path) {
            $this->createdFiles[] = public_path(ltrim($path, '/\\'));
        }
    }

    // ── Index (publik) ──

    public function test_index_publik_terurut_dan_memuat_foto_null(): void
    {
        PerangkatDesa::create(['nama' => 'Budi Santoso', 'jabatan' => 'Kepala Desa', 'sort_order' => 2]);
        PerangkatDesa::create(['nama' => 'Ani Rahayu', 'jabatan' => 'Sekretaris', 'sort_order' => 1]);

        $res = $this->getJson('/api/perangkat-desa');

        $res->assertStatus(200)
            ->assertJson(['status' => 'success'])
            ->assertJsonStructure(['status', 'data' => ['*' => ['id', 'nama', 'jabatan', 'foto', 'sort_order']]]);

        $data = $res->json('data');
        $this->assertCount(2, $data);
        $this->assertSame('Ani Rahayu', $data[0]['nama']);
        $this->assertNull($data[0]['foto']);
        $this->assertSame('Budi Santoso', $data[1]['nama']);
    }

    public function test_index_publik_memuat_url_foto(): void
    {
        $filename = 'test-perangkat-'.uniqid().'.jpg';
        $fullPath = public_path('uploads/'.$filename);
        file_put_contents($fullPath, 'fake image content');
        $this->trackFile('/uploads/'.$filename);

        PerangkatDesa::create(['nama' => 'Cici Dewi', 'jabatan' => 'Bendahara', 'foto_path' => '/uploads/'.$filename, 'sort_order' => 1]);

        $res = $this->getJson('/api/perangkat-desa');
        $res->assertStatus(200);
        $this->assertNotNull($res->json('data.0.foto'));
        $this->assertStringContainsString($filename, $res->json('data.0.foto'));
    }

    // ── Store (admin) ──

    public function test_store_ditolak_tanpa_token(): void
    {
        $this->postJson('/api/perangkat-desa', ['nama' => 'Tes', 'jabatan' => 'Tes'])
            ->assertStatus(401);
    }

    public function test_store_ditolak_untuk_warga(): void
    {
        Sanctum::actingAs($this->makeWarga());

        $this->postJson('/api/perangkat-desa', ['nama' => 'Tes Warga', 'jabatan' => 'Kepala RT'])
            ->assertStatus(403)
            ->assertJson(['status' => 'error', 'message' => 'Akses ditolak.']);
    }

    public function test_store_valid_tanpa_foto(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $res = $this->postJson('/api/perangkat-desa', [
            'nama' => 'Dedi Kurniawan',
            'jabatan' => 'Kepala Dusun',
        ]);

        $res->assertStatus(201)
            ->assertJson(['status' => 'success'])
            ->assertJsonPath('data.nama', 'Dedi Kurniawan')
            ->assertJsonPath('data.jabatan', 'Kepala Dusun');

        $this->assertNull($res->json('data.foto'));
        $this->assertDatabaseHas('perangkat_desa', ['nama' => 'Dedi Kurniawan']);
    }

    public function test_store_valid_dengan_foto(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $file = UploadedFile::fake()->image('perangkat.jpg', 400, 400);

        $res = $this->postJson('/api/perangkat-desa', [
            'nama' => 'Eko Prasetyo',
            'jabatan' => 'Kaur Keuangan',
            'foto' => $file,
        ]);

        $res->assertStatus(201)
            ->assertJson(['status' => 'success']);

        $this->assertNotNull($res->json('data.foto'));
        $this->trackFile($res->json('data.foto'));
    }

    public function test_store_sort_order_otomatis(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        PerangkatDesa::create(['nama' => 'Aaa', 'jabatan' => 'Jab', 'sort_order' => 5]);

        $res = $this->postJson('/api/perangkat-desa', [
            'nama' => 'Bbb Ccc',
            'jabatan' => 'Jabatan',
        ]);

        $res->assertStatus(201);
        $this->assertSame(6, $res->json('data.sort_order'));
    }

    public function test_store_validasi_nama_dan_jabatan(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $this->postJson('/api/perangkat-desa', ['nama' => '', 'jabatan' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['nama', 'jabatan']);

        $this->postJson('/api/perangkat-desa', ['nama' => 'AB', 'jabatan' => 'X'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['nama', 'jabatan']);
    }

    public function test_store_validasi_foto_non_gambar(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $file = UploadedFile::fake()->create('dokumen.pdf', 500, 'application/pdf');

        $this->postJson('/api/perangkat-desa', [
            'nama' => 'Farid Hidayat',
            'jabatan' => 'Staf Desa',
            'foto' => $file,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['foto']);
    }

    // ── Update ──

    public function test_update_mengganti_foto_menghapus_file_lama(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $oldFilename = 'perangkat-old-'.uniqid().'.jpg';
        $oldPath = public_path('uploads/'.$oldFilename);
        file_put_contents($oldPath, 'old image');
        $this->trackFile('/uploads/'.$oldFilename);

        $item = PerangkatDesa::create([
            'nama' => 'Gita Lestari',
            'jabatan' => 'Sekretaris',
            'foto_path' => '/uploads/'.$oldFilename,
            'sort_order' => 1,
        ]);

        $newFile = UploadedFile::fake()->image('new-foto.jpg', 400, 400);

        $res = $this->postJson('/api/perangkat-desa/'.$item->id, [
            'nama' => 'Gita Lestari',
            'jabatan' => 'Sekretaris',
            'foto' => $newFile,
        ]);

        $res->assertStatus(200)
            ->assertJson(['status' => 'success']);

        $this->assertNotNull($res->json('data.foto'));
        $this->trackFile($res->json('data.foto'));
        $this->assertFileDoesNotExist($oldPath);
    }

    public function test_update_hapus_foto_menghapus_file(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $filename = 'perangkat-hapus-'.uniqid().'.jpg';
        $fullPath = public_path('uploads/'.$filename);
        file_put_contents($fullPath, 'image to delete');
        $this->trackFile('/uploads/'.$filename);

        $item = PerangkatDesa::create([
            'nama' => 'Hadi Susanto',
            'jabatan' => 'Modin',
            'foto_path' => '/uploads/'.$filename,
            'sort_order' => 1,
        ]);

        $res = $this->postJson('/api/perangkat-desa/'.$item->id, [
            'nama' => 'Hadi Susanto',
            'jabatan' => 'Modin',
            'hapus_foto' => true,
        ]);

        $res->assertStatus(200)
            ->assertJson(['status' => 'success']);

        $this->assertNull($res->json('data.foto'));
        $this->assertFileDoesNotExist($fullPath);
        $this->assertDatabaseHas('perangkat_desa', ['id' => $item->id, 'foto_path' => null]);
    }

    public function test_update_404_jika_id_tidak_ada(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $this->postJson('/api/perangkat-desa/99999', [
            'nama' => 'Tes Tidak Ada',
            'jabatan' => 'Jabatan',
        ])->assertStatus(404)
            ->assertJson(['status' => 'error']);
    }

    // ── Destroy ──

    public function test_destroy_menghapus_file_dan_baris(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $filename = 'perangkat-del-'.uniqid().'.jpg';
        $fullPath = public_path('uploads/'.$filename);
        file_put_contents($fullPath, 'delete me');
        $this->trackFile('/uploads/'.$filename);

        $item = PerangkatDesa::create([
            'nama' => 'Iman Firmansyah',
            'jabatan' => 'Kasun',
            'foto_path' => '/uploads/'.$filename,
            'sort_order' => 1,
        ]);

        $res = $this->deleteJson('/api/perangkat-desa/'.$item->id);

        $res->assertStatus(200)
            ->assertJson(['status' => 'success']);

        $this->assertDatabaseMissing('perangkat_desa', ['id' => $item->id]);
        $this->assertFileDoesNotExist($fullPath);
    }

    public function test_destroy_404_jika_id_tidak_ada(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $this->deleteJson('/api/perangkat-desa/99999')
            ->assertStatus(404)
            ->assertJson(['status' => 'error']);
    }
}
