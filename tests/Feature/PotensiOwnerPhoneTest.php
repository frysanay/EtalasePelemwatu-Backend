<?php

namespace Tests\Feature;

use App\Models\Potensi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PotensiOwnerPhoneTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function warga(string $phone): User
    {
        return User::factory()->create([
            'role' => 'warga',
            'phone' => $phone,
        ]);
    }

    private function potensi(?User $owner, string $name): Potensi
    {
        return Potensi::create([
            'user_id' => $owner?->id,
            'name' => $name,
            'owner_name' => 'Pemilik '.$name,
            'whatsapp' => '081234567890',
            'address' => 'Jl. Desa',
            'description' => 'Deskripsi '.$name,
            'status' => 'approved',
        ]);
    }

    public function test_admin_index_dan_detail_memuat_nomor_akun_pemilik(): void
    {
        $owner = $this->warga('081298765432');
        $ownedPotensi = $this->potensi($owner, 'Potensi Milik Warga');
        $ownerlessPotensi = $this->potensi(null, 'Potensi Tanpa Pemilik');
        Sanctum::actingAs($this->admin());

        $index = $this->getJson('/api/potensi')->assertOk();
        $rows = collect($index->json('data'))->keyBy('id');
        $this->assertSame($owner->phone, $rows->get($ownedPotensi->id)['owner_phone']);
        $this->assertNull($rows->get($ownerlessPotensi->id)['owner_phone']);

        $this->getJson('/api/potensi/'.$ownedPotensi->id)
            ->assertOk()
            ->assertJsonPath('data.owner_phone', $owner->phone);

        $this->getJson('/api/potensi/'.$ownerlessPotensi->id)
            ->assertOk()
            ->assertJsonPath('data.owner_phone', null);
    }

    public function test_respons_publik_tidak_memuat_nomor_akun_pemilik(): void
    {
        $owner = $this->warga('081298765432');
        $this->potensi($owner, 'Potensi Publik');

        $response = $this->getJson('/api/potensi')->assertOk();

        $this->assertArrayNotHasKey('owner_phone', $response->json('data.0'));
    }
}
