<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RecaptchaWargaTest extends TestCase
{
    use RefreshDatabase;

    private function makeWarga(array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => 'Warga Test',
            'phone' => '081234567890',
            'password' => Hash::make('password123'),
            'role' => 'warga',
        ], $overrides));
    }

    private function registerPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Budi Santoso',
            'email' => 'budi.recaptcha@example.com',
            'phone' => '081298765432',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ], $overrides);
    }

    private function loginPayload(array $overrides = []): array
    {
        return array_merge([
            'login' => '081234567890',
            'password' => 'password123',
        ], $overrides);
    }

    // ── 1. Secret kosong → fitur nonaktif, request lolos tanpa token ──────────

    public function test_register_lolos_tanpa_token_jika_secret_kosong(): void
    {
        config(['services.recaptcha.secret' => '']);

        $res = $this->postJson('/api/warga/register', $this->registerPayload());

        $res->assertCreated()->assertJsonPath('status', 'success');
    }

    public function test_login_lolos_tanpa_token_jika_secret_kosong(): void
    {
        config(['services.recaptcha.secret' => '']);
        $this->makeWarga();

        $res = $this->postJson('/api/warga/login', $this->loginPayload());

        $res->assertOk()->assertJsonPath('status', 'success');
    }

    // ── 2. Secret terisi + tidak ada token → 422 ──────────────────────────────

    public function test_register_ditolak_jika_secret_terisi_tapi_token_tidak_dikirim(): void
    {
        config(['services.recaptcha.secret' => 'test-secret']);
        Http::fake();

        $res = $this->postJson('/api/warga/register', $this->registerPayload());

        $res->assertStatus(422)->assertJsonPath('status', 'error');
        Http::assertNothingSent();
    }

    public function test_login_ditolak_jika_secret_terisi_tapi_token_tidak_dikirim(): void
    {
        config(['services.recaptcha.secret' => 'test-secret']);
        Http::fake();
        $this->makeWarga();

        $res = $this->postJson('/api/warga/login', $this->loginPayload());

        $res->assertStatus(422)->assertJsonPath('status', 'error');
        Http::assertNothingSent();
    }

    // ── 3. Secret terisi + Google balas success:false → 422 ──────────────────

    public function test_register_ditolak_jika_google_balas_success_false(): void
    {
        config(['services.recaptcha.secret' => 'test-secret']);
        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify' => Http::response(['success' => false], 200),
        ]);

        $res = $this->postJson('/api/warga/register', $this->registerPayload([
            'recaptcha_token' => 'invalid-token',
        ]));

        $res->assertStatus(422)->assertJsonPath('status', 'error');
    }

    public function test_login_ditolak_jika_google_balas_success_false(): void
    {
        config(['services.recaptcha.secret' => 'test-secret']);
        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify' => Http::response(['success' => false], 200),
        ]);
        $this->makeWarga();

        $res = $this->postJson('/api/warga/login', $this->loginPayload([
            'recaptcha_token' => 'invalid-token',
        ]));

        $res->assertStatus(422)->assertJsonPath('status', 'error');
    }

    // ── 4. Secret terisi + Google balas success:true → request lolos ─────────

    public function test_register_lolos_jika_google_balas_success_true(): void
    {
        config(['services.recaptcha.secret' => 'test-secret']);
        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true], 200),
        ]);

        $res = $this->postJson('/api/warga/register', $this->registerPayload([
            'recaptcha_token' => 'valid-token',
        ]));

        $res->assertCreated()->assertJsonPath('status', 'success');
    }

    public function test_login_lolos_jika_google_balas_success_true(): void
    {
        config(['services.recaptcha.secret' => 'test-secret']);
        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true], 200),
        ]);
        $this->makeWarga();

        $res = $this->postJson('/api/warga/login', $this->loginPayload([
            'recaptcha_token' => 'valid-token',
        ]));

        $res->assertOk()->assertJsonPath('status', 'success');
    }
}
