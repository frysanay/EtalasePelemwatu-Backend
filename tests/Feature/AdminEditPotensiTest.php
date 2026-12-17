<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Potensi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminEditPotensiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function potensi(array $attributes = []): Potensi
    {
        $category = Category::first() ?? Category::create(['name' => 'Usaha & Produk']);

        return Potensi::create(array_merge([
            'category_id' => $category->id,
            'name' => 'Usaha Uji',
            'owner_name' => 'Budi Santoso',
            'whatsapp' => '081234567890',
            'address' => 'Jl. Raya Pelemwatu No. 1',
            'description' => 'Deskripsi usaha yang cukup panjang dan jelas.',
            'status' => 'pending',
        ], $attributes));
    }

    public function test_update_whatsapp_saja_tidak_memvalidasi_deskripsi_lama(): void
    {
        Sanctum::actingAs($this->admin());
        $potensi = $this->potensi();
        DB::table('potensi')->where('id', $potensi->id)->update([
            'description' => 'Deskripsi lama berisi aaaaaaaaa berulang.',
        ]);

        $this->putJson("/api/potensi/{$potensi->id}", [
            'whatsapp' => '081298765432',
        ])->assertOk();

        $this->assertDatabaseHas('potensi', [
            'id' => $potensi->id,
            'whatsapp' => '081298765432',
            'description' => 'Deskripsi lama berisi aaaaaaaaa berulang.',
        ]);
    }

    public function test_update_menormalkan_nomor_whatsapp_dalam_tiga_format(): void
    {
        Sanctum::actingAs($this->admin());
        $formats = [
            '+62 812-3456-7890',
            '6281234567890',
            '0812 3456 7890',
        ];

        foreach ($formats as $index => $number) {
            $potensi = $this->potensi(['name' => 'Usaha Uji '.$index]);

            $this->putJson("/api/potensi/{$potensi->id}", ['whatsapp' => $number])
                ->assertOk();

            $this->assertSame('081234567890', $potensi->fresh()->whatsapp);
        }
    }

    public function test_update_menolak_nomor_whatsapp_tidak_valid_dengan_pesan_indonesia(): void
    {
        Sanctum::actingAs($this->admin());
        $potensi = $this->potensi();

        $this->putJson("/api/potensi/{$potensi->id}", ['whatsapp' => '12345'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.whatsapp.0', 'Nomor telepon tidak valid. Contoh: 08123456789.');
    }

    public function test_update_menerima_nama_pemilik_dengan_petikan_melengkung(): void
    {
        Sanctum::actingAs($this->admin());
        $potensi = $this->potensi();

        $this->putJson("/api/potensi/{$potensi->id}", ['owner_name' => 'D’Angelo'])
            ->assertOk();

        $this->assertSame('D’Angelo', $potensi->fresh()->owner_name);
    }

    public function test_update_status_rejected_mewajibkan_alasan_dan_mencatat_review(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $potensi = $this->potensi(['status' => 'pending']);

        $this->putJson("/api/potensi/{$potensi->id}", ['status' => 'rejected'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.rejection_reason.0', 'Alasan penolakan wajib diisi.');

        Carbon::setTestNow('2026-11-30 01:00:00');
        try {
            $this->putJson("/api/potensi/{$potensi->id}", [
                'status' => 'rejected',
                'rejection_reason' => 'Informasi belum lengkap.',
            ])->assertOk();
        } finally {
            Carbon::setTestNow();
        }

        $updated = $potensi->fresh();
        $this->assertSame('rejected', $updated->status);
        $this->assertSame('Informasi belum lengkap.', $updated->rejection_reason);
        $this->assertSame($admin->id, $updated->reviewed_by);
        $this->assertNotNull($updated->reviewed_at);
    }

    public function test_update_dari_rejected_ke_approved_menghapus_alasan(): void
    {
        Sanctum::actingAs($this->admin());
        $potensi = $this->potensi([
            'status' => 'rejected',
            'rejection_reason' => 'Informasi belum lengkap.',
        ]);

        $this->putJson("/api/potensi/{$potensi->id}", ['status' => 'approved'])
            ->assertOk();

        $this->assertSame('approved', $potensi->fresh()->status);
        $this->assertNull($potensi->fresh()->rejection_reason);
    }

    public function test_status_tidak_berubah_tidak_memperbarui_reviewed_at(): void
    {
        Sanctum::actingAs($this->admin());
        $potensi = $this->potensi([
            'status' => 'approved',
            'reviewed_at' => '2026-11-29 12:00:00',
        ]);
        $reviewedAt = $potensi->fresh()->reviewed_at;

        Carbon::setTestNow('2026-11-30 01:00:00');
        try {
            $this->putJson("/api/potensi/{$potensi->id}", ['status' => 'approved'])
                ->assertOk();
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame($reviewedAt, $potensi->fresh()->reviewed_at);
    }

    public function test_update_memerlukan_admin_dan_potensi_yang_ada(): void
    {
        $potensi = $this->potensi();

        $this->putJson("/api/potensi/{$potensi->id}", ['name' => 'Nama Baru'])
            ->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(['role' => 'warga']));
        $this->putJson("/api/potensi/{$potensi->id}", ['name' => 'Nama Baru'])
            ->assertForbidden();

        Sanctum::actingAs($this->admin());
        $this->putJson('/api/potensi/999999', ['name' => 'Nama Baru'])
            ->assertNotFound();
    }
}
