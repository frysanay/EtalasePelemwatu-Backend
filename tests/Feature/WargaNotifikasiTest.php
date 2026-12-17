<?php

namespace Tests\Feature;

use App\Models\Potensi;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WargaNotifikasiTest extends TestCase
{
    use RefreshDatabase;

    private function makeWarga(array $overrides = []): User
    {
        $verifiedAt = array_key_exists('email_verified_at', $overrides)
            ? $overrides['email_verified_at']
            : now();
        unset($overrides['email_verified_at']);

        $user = User::create(array_merge([
            'name' => 'Warga Notifikasi',
            'email' => 'warga-'.uniqid('', true).'@example.com',
            'phone' => '081234567890',
            'password' => Hash::make('password123'),
            'role' => 'warga',
        ], $overrides));

        if ($verifiedAt !== null) {
            $user->forceFill(['email_verified_at' => $verifiedAt])->save();
        }

        return $user;
    }

    private function makeAdmin(): User
    {
        return User::factory()->admin()->create();
    }

    private function potensi(User $user, array $overrides = []): Potensi
    {
        return Potensi::create(array_merge([
            'user_id' => $user->id,
            'name' => 'Potensi Notifikasi '.uniqid(),
            'owner_name' => $user->name,
            'whatsapp' => $user->phone,
            'address' => 'Jl. Desa Pelemwatu',
            'description' => 'Deskripsi potensi untuk pengujian.',
            'status' => 'pending',
        ], $overrides));
    }

    public function test_endpoint_hanya_dapat_diakses_warga(): void
    {
        $this->getJson('/api/warga/notifikasi')->assertUnauthorized();
        $this->postJson('/api/warga/notifikasi/baca')->assertUnauthorized();

        Sanctum::actingAs($this->makeAdmin());
        $this->getJson('/api/warga/notifikasi')->assertForbidden();
        $this->postJson('/api/warga/notifikasi/baca')->assertForbidden();
    }

    public function test_index_hanya_memuat_review_milik_warga_dengan_unread_yang_benar(): void
    {
        $warga = $this->makeWarga();
        $wargaLain = $this->makeWarga(['phone' => '081234567891']);
        $reviewedAt = Carbon::parse('2026-11-29 10:00:00');
        $approved = $this->potensi($warga, [
            'name' => 'Potensi Disetujui',
            'status' => 'approved',
            'reviewed_at' => $reviewedAt,
            'warga_seen_review_at' => $reviewedAt->copy()->subMinute(),
        ]);
        $rejected = $this->potensi($warga, [
            'name' => 'Potensi Ditolak',
            'status' => 'rejected',
            'reviewed_at' => $reviewedAt->copy()->addMinute(),
            'rejection_reason' => 'Data belum lengkap.',
        ]);
        $alreadyRead = $this->potensi($warga, [
            'name' => 'Potensi Sudah Dibaca',
            'status' => 'approved',
            'reviewed_at' => $reviewedAt->copy()->subMinute(),
            'warga_seen_review_at' => $reviewedAt->copy()->subMinute(),
        ]);
        $pending = $this->potensi($warga, [
            'status' => 'pending',
            'reviewed_at' => $reviewedAt,
        ]);
        $withoutReview = $this->potensi($warga, [
            'status' => 'approved',
            'reviewed_at' => null,
        ]);
        $otherWarga = $this->potensi($wargaLain, [
            'status' => 'approved',
            'reviewed_at' => $reviewedAt,
        ]);
        Sanctum::actingAs($warga);

        $response = $this->getJson('/api/warga/notifikasi')->assertOk();
        $items = collect($response->json('data'))->keyBy('id');

        $this->assertSame([$rejected->id, $approved->id, $alreadyRead->id], $items->keys()->all());
        $this->assertTrue($items->get($approved->id)['unread']);
        $this->assertTrue($items->get($rejected->id)['unread']);
        $this->assertFalse($items->get($alreadyRead->id)['unread']);
        $this->assertArrayNotHasKey('rejection_reason', $items->get($approved->id));
        $this->assertSame('Data belum lengkap.', $items->get($rejected->id)['rejection_reason']);
        $this->assertSame(2, $response->json('meta.unread_count'));
        $this->assertArrayNotHasKey($pending->id, $items->all());
        $this->assertArrayNotHasKey($withoutReview->id, $items->all());
        $this->assertArrayNotHasKey($otherWarga->id, $items->all());
    }

    public function test_unread_count_menghitung_semua_notifikasi_di_luar_batas_daftar(): void
    {
        $warga = $this->makeWarga();
        for ($i = 1; $i <= 12; $i++) {
            $this->potensi($warga, [
                'status' => 'approved',
                'reviewed_at' => now()->addSeconds($i),
            ]);
        }
        Sanctum::actingAs($warga);

        $response = $this->getJson('/api/warga/notifikasi')->assertOk();

        $this->assertCount(10, $response->json('data'));
        $this->assertSame(12, $response->json('meta.unread_count'));
    }

    public function test_tandai_dibaca_menandai_satu_semua_dan_menolak_potensi_milik_warga_lain(): void
    {
        $warga = $this->makeWarga();
        $wargaLain = $this->makeWarga(['phone' => '081234567891']);
        $first = $this->potensi($warga, ['status' => 'approved', 'reviewed_at' => now()]);
        $second = $this->potensi($warga, ['status' => 'rejected', 'reviewed_at' => now()]);
        $foreign = $this->potensi($wargaLain, ['status' => 'approved', 'reviewed_at' => now()]);
        Sanctum::actingAs($warga);

        $this->postJson('/api/warga/notifikasi/baca', ['id' => $first->id])
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 1);
        $this->assertNotNull($first->fresh()->warga_seen_review_at);
        $this->assertNull($second->fresh()->warga_seen_review_at);

        $this->postJson('/api/warga/notifikasi/baca', ['id' => $foreign->id])->assertNotFound();
        $this->postJson('/api/warga/notifikasi/baca', ['id' => PHP_INT_MAX])->assertNotFound();

        $this->postJson('/api/warga/notifikasi/baca')
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 0);
        $this->assertNotNull($second->fresh()->warga_seen_review_at);
    }

    public function test_review_ulang_membuat_notifikasi_kembali_unread(): void
    {
        $warga = $this->makeWarga();
        $admin = $this->makeAdmin();
        $firstReview = Carbon::parse('2026-11-29 10:00:00');
        $nextReview = Carbon::parse('2026-11-29 11:00:00');
        $potensi = $this->potensi($warga, [
            'status' => 'approved',
            'reviewed_at' => $firstReview,
            'warga_seen_review_at' => $firstReview,
        ]);

        try {
            Carbon::setTestNow($firstReview);
            Sanctum::actingAs($warga);
            $this->getJson('/api/warga/notifikasi')
                ->assertOk()
                ->assertJsonPath('meta.unread_count', 0);

            Carbon::setTestNow($nextReview);
            Sanctum::actingAs($admin);
            $this->postJson('/api/potensi/'.$potensi->id.'/review', ['status' => 'approved'])->assertOk();

            Sanctum::actingAs($warga);
            $this->getJson('/api/warga/notifikasi')
                ->assertOk()
                ->assertJsonPath('meta.unread_count', 1);
        } finally {
            Carbon::setTestNow();
        }
    }
}
