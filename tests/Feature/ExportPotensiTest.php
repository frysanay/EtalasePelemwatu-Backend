<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Potensi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExportPotensiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create(['email' => 'admin@test.id', 'password' => 'Rahasia123']);
    }

    private function warga(): User
    {
        return User::factory()->create([
            'email' => 'warga@test.id',
            'password' => 'Rahasia123',
            'role' => 'warga',
        ]);
    }

    private function makePotensi(array $overrides = []): Potensi
    {
        return Potensi::create(array_merge([
            'name' => 'Usaha Uji',
            'owner_name' => 'Budi Santoso',
            'whatsapp' => '081234567890',
            'address' => 'Jl. Melati No. 12',
            'description' => 'Deskripsi usaha untuk pengujian.',
            'status' => 'approved',
        ], $overrides));
    }

    // ── 1. Admin mendapat 200, Content-Type text/csv, diawali BOM ────────────

    public function test_admin_mendapat_csv_200_dengan_bom(): void
    {
        Sanctum::actingAs($this->admin());
        $this->makePotensi();

        $res = $this->get('/api/admin/export/potensi', ['Accept' => 'text/csv']);

        $res->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type') ?? '');

        $content = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content, 'File harus diawali BOM UTF-8');
    }

    // ── 2. Baris header sesuai ────────────────────────────────────────────────

    public function test_baris_header_csv_sesuai(): void
    {
        Sanctum::actingAs($this->admin());

        $res = $this->get('/api/admin/export/potensi', ['Accept' => 'text/csv']);
        $res->assertOk();

        $content = $res->streamedContent();
        // Hapus BOM sebelum parsing
        $content = ltrim($content, "\xEF\xBB\xBF");
        $lines = explode("\n", $content);
        $header = str_getcsv($lines[0], ';');

        $expected = [
            'ID', 'Nama', 'Kategori', 'Pemilik', 'WhatsApp',
            'Alamat', 'Lokasi', 'Deskripsi', 'Status',
            'Dibuat', 'Ditinjau', 'Alasan Penolakan', 'Jumlah Foto',
        ];

        $this->assertSame($expected, $header);
    }

    // ── 3. Memuat potensi berstatus pending dan rejected ─────────────────────

    public function test_csv_memuat_semua_status_termasuk_pending_dan_rejected(): void
    {
        Sanctum::actingAs($this->admin());
        $this->makePotensi(['name' => 'Potensi Approved', 'status' => 'approved']);
        $this->makePotensi(['name' => 'Potensi Pending', 'status' => 'pending']);
        $this->makePotensi(['name' => 'Potensi Rejected', 'status' => 'rejected']);

        $res = $this->get('/api/admin/export/potensi', ['Accept' => 'text/csv']);
        $res->assertOk();

        $content = $res->streamedContent();
        $this->assertStringContainsString('Potensi Approved', $content);
        $this->assertStringContainsString('Potensi Pending', $content);
        $this->assertStringContainsString('Potensi Rejected', $content);
    }

    // ── 4. Tanpa login → 401 ─────────────────────────────────────────────────

    public function test_tanpa_login_ditolak_401(): void
    {
        $this->getJson('/api/admin/export/potensi')->assertStatus(401);
    }

    // ── 5. Role warga → 403 ──────────────────────────────────────────────────

    public function test_role_warga_ditolak_403(): void
    {
        Sanctum::actingAs($this->warga());
        $this->getJson('/api/admin/export/potensi')->assertStatus(403);
    }

    // ── 6. Nama diawali "=" mendapat awalan petik tunggal (formula injection) ─

    public function test_nama_diawali_sama_dengan_mendapat_awalan_petik_tunggal(): void
    {
        Sanctum::actingAs($this->admin());
        $this->makePotensi(['name' => '=HYPERLINK("http://evil.example","klik")']);

        $res = $this->get('/api/admin/export/potensi', ['Accept' => 'text/csv']);
        $res->assertOk();

        $content = $res->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $content, 'Nama berbahaya harus diawali petik tunggal');
        $this->assertStringNotContainsString(';=HYPERLINK', $content, 'Nama tanpa awalan petik tidak boleh ada di CSV');
    }

    // ── 7. Pemisah kolom adalah titik koma ───────────────────────────────────

    public function test_pemisah_kolom_adalah_titik_koma(): void
    {
        Sanctum::actingAs($this->admin());
        $this->makePotensi();

        $res = $this->get('/api/admin/export/potensi', ['Accept' => 'text/csv']);
        $res->assertOk();

        $content = ltrim($res->streamedContent(), "\xEF\xBB\xBF");
        $firstLine = strtok($content, "\n");

        $this->assertGreaterThan(0, substr_count($firstLine, ';'), 'Header harus menggunakan titik koma sebagai pemisah');
        $cols = str_getcsv($firstLine, ';');
        $this->assertCount(13, $cols, 'Header harus punya 13 kolom');
    }

    // ── 8. Kategori dari relasi ditampilkan dengan benar ─────────────────────

    public function test_kategori_dari_relasi_tampil_di_csv(): void
    {
        Sanctum::actingAs($this->admin());
        $cat = Category::create(['name' => 'Usaha Kuliner']);
        $this->makePotensi(['name' => 'Warung Makan', 'category_id' => $cat->id]);

        $res = $this->get('/api/admin/export/potensi', ['Accept' => 'text/csv']);
        $res->assertOk();

        $content = $res->streamedContent();
        $this->assertStringContainsString('Usaha Kuliner', $content);
    }

    public function test_csv_mengekspor_baris_dengan_kolom_nullable_null_tanpa_terpotong(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $this->makePotensi([
            'name' => 'Potensi Nullable',
            'category_id' => null,
            'whatsapp' => null,
            'address' => null,
            'description' => null,
            'location' => null,
            'rejection_reason' => null,
        ]);

        $category = Category::create(['name' => 'Usaha Lengkap']);
        $this->makePotensi([
            'name' => 'Potensi Lengkap',
            'category_id' => $category->id,
            'whatsapp' => '081234567890',
            'address' => 'Jl. Melati No. 12',
            'description' => 'Deskripsi usaha lengkap.',
            'location' => '-7.123, 112.456',
            'status' => 'rejected',
            'reviewed_by' => $admin->id,
            'rejection_reason' => 'Data perlu diperbaiki.',
        ]);

        $res = $this->get('/api/admin/export/potensi', ['Accept' => 'text/csv']);

        $res->assertOk();
        $content = ltrim($res->streamedContent(), "\xEF\xBB\xBF");
        $lines = explode("\n", rtrim($content, "\r\n"));

        $this->assertCount(3, $lines, 'CSV harus memuat header dan kedua baris potensi.');
        $this->assertStringContainsString('Potensi Nullable', $content);
        $this->assertStringContainsString('Potensi Lengkap', $content);
        $this->assertCount(13, str_getcsv(rtrim($lines[0], "\r"), ';'));

        foreach (array_slice($lines, 1) as $line) {
            $this->assertCount(13, str_getcsv(rtrim($line, "\r"), ';'));
        }
    }
}
