<?php

namespace Tests\Feature;

use App\Mail\VerifikasiEmailWarga;
use App\Models\Potensi;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class WargaEmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function makeWarga(array $overrides = []): User
    {
        $verifiedAt = $overrides['email_verified_at'] ?? null;
        unset($overrides['email_verified_at']);

        $user = User::create(array_merge([
            'name' => 'Warga Test',
            'email' => 'warga-'.uniqid('', true).'@example.com',
            'phone' => '0812'.str_pad((string) random_int(1000000, 99999999), 8, '0', STR_PAD_LEFT),
            'password' => Hash::make('password123'),
            'role' => 'warga',
        ], $overrides));

        if ($verifiedAt !== null) {
            $user->forceFill(['email_verified_at' => $verifiedAt])->save();
        }

        return $user;
    }

    private function makeAdmin(array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => 'Admin Test',
            'email' => 'admin-'.uniqid('', true).'@pelemwatu.desa.id',
            'password' => Hash::make('password123'),
            'role' => 'admin',
        ], $overrides));
    }

    // ─── Register ─────────────────────────────────────────────

    public function test_register_wajib_email_dan_mengirim_verifikasi_serta_tolak_duplikat_case_insensitive(): void
    {
        Mail::fake();

        // Tanpa email -> 422
        $this->postJson('/api/warga/register', [
            'name' => 'Budi Santoso',
            'phone' => '081234567890',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);

        // Dengan email campuran huruf besar/kecil & spasi -> 201, tersimpan huruf kecil, email terkirim
        $res = $this->postJson('/api/warga/register', [
            'name' => 'Budi Santoso',
            'email' => '  Budi@Example.COM ',
            'phone' => '081234567890',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $res->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.email_verification_sent', true)
            ->assertJsonPath('data.user.email', 'budi@example.com')
            ->assertJsonPath('data.user.email_verified', false);

        Mail::assertSent(VerifikasiEmailWarga::class, function (VerifikasiEmailWarga $mail) {
            return $mail->hasTo('budi@example.com')
                && str_contains($mail->verificationUrl, '/verifikasi-email/')
                && str_contains($mail->verificationUrl, 'signature=');
        });

        // Email ganda beda kapital -> 422
        $this->postJson('/api/warga/register', [
            'name' => 'Siti Aminah',
            'email' => 'BUDI@example.com',
            'phone' => '081234567891',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    public function test_kegagalan_pengiriman_email_saat_register_tidak_menggagalkan_pembuatan_akun(): void
    {
        $pending = Mockery::mock();
        $pending->shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP gagal'));
        Mail::shouldReceive('to')->once()->with('gagalmail@example.com')->andReturn($pending);

        $res = $this->postJson('/api/warga/register', [
            'name' => 'Sari Dewi',
            'email' => 'gagalmail@example.com',
            'phone' => '081234567892',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $res->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.email_verification_sent', false)
            ->assertJsonPath('data.user.email_verified', false);

        $this->assertDatabaseHas('users', [
            'email' => 'gagalmail@example.com',
            'role' => 'warga',
        ]);
    }

    // ─── Verifikasi Link ──────────────────────────────────────

    public function test_tautan_verifikasi_valid_idempoten_dan_isi_mailable(): void
    {
        Mail::fake();

        $this->postJson('/api/warga/register', [
            'name' => 'Andi Wijaya',
            'email' => 'andi@example.com',
            'phone' => '081234567893',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated();

        $capturedUrl = null;
        Mail::assertSent(VerifikasiEmailWarga::class, function (VerifikasiEmailWarga $mail) use (&$capturedUrl) {
            $capturedUrl = $mail->verificationUrl;
            $mail->assertHasSubject('Konfirmasi Email Akun EtalasePelemwatu');
            $mail->assertSeeInHtml('Andi Wijaya');
            $mail->assertSeeInHtml('Verifikasi Email');
            $mail->assertSeeInHtml('Tautan berlaku 24 jam');

            return $mail->hasTo('andi@example.com');
        });

        $user = User::where('email', 'andi@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);

        // Klik tautan pertama kali -> berhasil
        $this->get($capturedUrl)->assertRedirect('/register?verifikasi=berhasil');
        $firstVerifiedAt = $user->fresh()->email_verified_at;
        $this->assertNotNull($firstVerifiedAt);

        // Klik tautan kedua kali -> tetap berhasil (idempotent)
        $this->get($capturedUrl)->assertRedirect('/register?verifikasi=berhasil');
        $this->assertTrue($user->fresh()->email_verified_at->equalTo($firstVerifiedAt));
    }

    public function test_tautan_rusak_kedaluwarsa_dan_hash_salah_gagal_verifikasi(): void
    {
        $createdAt = Carbon::parse('2026-12-12 10:00:00');

        try {
            Carbon::setTestNow($createdAt);
            Mail::fake();

            $this->postJson('/api/warga/register', [
                'name' => 'Rudi Hartono',
                'email' => 'rudi@example.com',
                'phone' => '081234567894',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])->assertCreated();

            $url = null;
            Mail::assertSent(VerifikasiEmailWarga::class, function (VerifikasiEmailWarga $mail) use (&$url) {
                $url = $mail->verificationUrl;

                return true;
            });

            $user = User::where('email', 'rudi@example.com')->firstOrFail();

            // 1. Tanda tangan rusak
            $tamperedUrl = substr($url, 0, -1).(substr($url, -1) === 'a' ? 'b' : 'a');
            $this->get($tamperedUrl)->assertRedirect('/register?verifikasi=gagal');
            $this->assertNull($user->fresh()->email_verified_at);

            // 2. Hash tidak cocok (tanda tangan sah untuk hash salah)
            $wrongHashUrl = URL::temporarySignedRoute('warga.email.verify', now()->addHours(24), [
                'id' => $user->id,
                'hash' => sha1('bukan-email-rudi@example.com'),
            ]);
            $this->get($wrongHashUrl)->assertRedirect('/register?verifikasi=gagal');
            $this->assertNull($user->fresh()->email_verified_at);

            // 3. Kedaluwarsa (+25 jam)
            Carbon::setTestNow($createdAt->copy()->addHours(25));
            $this->get($url)->assertRedirect('/register?verifikasi=gagal');
            $this->assertNull($user->fresh()->email_verified_at);
        } finally {
            Carbon::setTestNow();
        }
    }

    // ─── Pembatasan Akses & Payload email_verified ────────────

    public function test_pembatasan_warga_belum_verifikasi_dan_kelonggaran_setelah_verifikasi(): void
    {
        Mail::fake();

        $warga = $this->makeWarga([
            'email' => 'belum@example.com',
            'phone' => '081234567895',
            'email_verified_at' => null,
        ]);
        $potensi = Potensi::create([
            'user_id' => $warga->id,
            'name' => 'Warung Uji',
            'owner_name' => 'Warga Test',
            'whatsapp' => $warga->phone,
            'address' => 'Jl. Pelemwatu No. 10',
            'description' => 'Deskripsi potensi warga untuk uji verifikasi email.',
            'status' => 'pending',
        ]);

        $token = $warga->createToken('warga-test')->plainTextToken;

        // Payload verify & profile & login memiliki email_verified false
        $this->withToken($token)->getJson('/api/warga/verify')
            ->assertOk()
            ->assertJsonPath('data.user.email_verified', false);
        $this->withToken($token)->getJson('/api/warga/profile')
            ->assertOk()
            ->assertJsonPath('data.email_verified', false);
        $this->postJson('/api/warga/login', [
            'login' => $warga->phone,
            'password' => 'password123',
        ])->assertOk()->assertJsonPath('data.user.email_verified', false);

        // Route fitur penuh diblokir 403 email_unverified
        $this->withToken($token)->getJson('/api/warga/potensi')
            ->assertStatus(403)
            ->assertJson(['status' => 'error', 'code' => 'email_unverified']);
        $this->withToken($token)->postJson('/api/warga/potensi/'.$potensi->id, ['name' => 'Coba Ubah'])
            ->assertStatus(403)
            ->assertJson(['status' => 'error', 'code' => 'email_unverified']);
        $this->withToken($token)->getJson('/api/warga/notifikasi')
            ->assertStatus(403)
            ->assertJson(['status' => 'error', 'code' => 'email_unverified']);
        $this->withToken($token)->postJson('/api/warga/notifikasi/baca')
            ->assertStatus(403)
            ->assertJson(['status' => 'error', 'code' => 'email_unverified']);
        $this->withToken($token)->postJson('/api/potensi', [
            'name' => 'Usaha Diblokir',
            'owner_name' => 'Warga Test',
            'whatsapp' => '081234567895',
            'address' => 'Jl. Pelemwatu No. 10',
            'description' => 'Deskripsi usaha yang seharusnya diblokir karena email belum diverifikasi.',
        ])->assertStatus(403)->assertJson(['status' => 'error', 'code' => 'email_unverified']);

        // Ubah sandi via OTP juga wajib email terverifikasi -> 403 email_unverified
        $this->withToken($token)->postJson('/api/warga/password/send-otp')
            ->assertStatus(403)
            ->assertJson(['status' => 'error', 'code' => 'email_unverified']);
        $this->withToken($token)->putJson('/api/warga/password', [
            'change_token' => 'sembarang',
            'current_password' => 'password123',
            'password' => 'password456',
            'password_confirmation' => 'password456',
        ])->assertStatus(403)->assertJson(['status' => 'error', 'code' => 'email_unverified']);

        // Endpoint ringan (profile, email, logout) tetap berfungsi saat belum terverifikasi
        $this->withToken($token)->postJson('/api/warga/profile', ['name' => 'Nama Tetap Jalan'])
            ->assertOk();

        // Verifikasi akun -> semua route fitur penuh normal kembali
        $warga->forceFill(['email_verified_at' => now()])->save();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/warga/verify')
            ->assertOk()
            ->assertJsonPath('data.user.email_verified', true);
        $this->withToken($token)->getJson('/api/warga/potensi')->assertOk();
        $this->withToken($token)->postJson('/api/warga/potensi/'.$potensi->id, [
            'name' => 'Warung Lolos Verifikasi',
        ])->assertOk();
        $this->withToken($token)->getJson('/api/warga/notifikasi')->assertOk();
        $this->withToken($token)->postJson('/api/warga/notifikasi/baca')->assertOk();
        $this->withToken($token)->postJson('/api/potensi', [
            'name' => 'Usaha Terverifikasi',
            'owner_name' => 'Warga Test',
            'whatsapp' => '081234567895',
            'address' => 'Jl. Pelemwatu No. 11',
            'description' => 'Deskripsi usaha yang berhasil dikirim setelah email diverifikasi.',
        ])->assertCreated();

        // Logout tetap berfungsi
        $this->withToken($token)->postJson('/api/warga/logout')->assertOk();

        // Admin (walau email_verified_at null) dan tamu tetap dapat POST /api/potensi
        $this->app['auth']->forgetGuards();
        $admin = $this->makeAdmin(['email_verified_at' => null]);
        $adminToken = $admin->createToken('admin-test')->plainTextToken;
        $this->withToken($adminToken)->postJson('/api/potensi', [
            'name' => 'Usaha Dari Admin',
            'owner_name' => 'Admin Test',
            'whatsapp' => '081234567896',
            'address' => 'Jl. Pelemwatu No. 12',
            'description' => 'Deskripsi usaha yang dikirim oleh admin tanpa verifikasi email.',
        ])->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/potensi', [
            'name' => 'Usaha Dari Tamu',
            'owner_name' => 'Tamu Test',
            'whatsapp' => '081234567897',
            'address' => 'Jl. Pelemwatu No. 13',
            'description' => 'Deskripsi usaha yang dikirim oleh pengunjung tamu tanpa login.',
        ])->assertCreated();
    }

    // ─── Kirim Ulang Verifikasi ───────────────────────────────

    public function test_kirim_ulang_email_verifikasi_dan_rate_limit(): void
    {
        Mail::fake();

        // 1. Akun lama tanpa email -> 422
        $tanpaEmail = $this->makeWarga(['email' => null, 'email_verified_at' => null]);
        $tokenKosong = $tanpaEmail->createToken('t')->plainTextToken;
        $this->withToken($tokenKosong)->postJson('/api/warga/email/kirim-ulang')
            ->assertStatus(422)
            ->assertJson(['status' => 'error', 'message' => 'Tambahkan email terlebih dahulu.']);
        Mail::assertNothingSent();

        // 2. Sudah terverifikasi -> 200 tanpa kirim email
        $this->app['auth']->forgetGuards();
        $sudah = $this->makeWarga(['email' => 'sudah@example.com', 'email_verified_at' => now()]);
        $tokenSudah = $sudah->createToken('t')->plainTextToken;
        $this->withToken($tokenSudah)->postJson('/api/warga/email/kirim-ulang')
            ->assertOk()
            ->assertJson(['status' => 'success', 'message' => 'Email Anda sudah terverifikasi.']);
        Mail::assertNothingSent();

        // 3. Belum terverifikasi -> kirim email & panggilan kedua dalam 1 menit -> 429
        $this->app['auth']->forgetGuards();
        $belum = $this->makeWarga(['email' => 'ulang@example.com', 'email_verified_at' => null]);
        $tokenBelum = $belum->createToken('t')->plainTextToken;
        $this->withToken($tokenBelum)->postJson('/api/warga/email/kirim-ulang')
            ->assertOk()
            ->assertJson(['status' => 'success']);
        Mail::assertSent(VerifikasiEmailWarga::class, fn ($mail) => $mail->hasTo('ulang@example.com'));

        $this->withToken($tokenBelum)->postJson('/api/warga/email/kirim-ulang')
            ->assertStatus(429)
            ->assertJson(['status' => 'error']);
    }

    // ─── Ubah Email & Proteksi Endpoint Profil ────────────────

    public function test_ubah_email_wajib_sandi_mereset_verifikasi_dan_mematikan_tautan_lama(): void
    {
        Mail::fake();

        $wargaLain = $this->makeWarga(['email' => 'terpakai@example.com']);

        // Password salah -> 422
        $wargaSalah = $this->makeWarga([
            'email' => 'salah@example.com',
            'email_verified_at' => now(),
        ]);
        $this->withToken($wargaSalah->createToken('t')->plainTextToken)
            ->putJson('/api/warga/email', [
                'email' => 'baru-salah@example.com',
                'current_password' => 'salah123',
            ])->assertStatus(422);

        // Email sudah dipakai -> 422
        $this->app['auth']->forgetGuards();
        $wargaDup = $this->makeWarga([
            'email' => 'dup@example.com',
            'email_verified_at' => now(),
        ]);
        $this->withToken($wargaDup->createToken('t')->plainTextToken)
            ->putJson('/api/warga/email', [
                'email' => strtoupper($wargaLain->email),
                'current_password' => 'password123',
            ])->assertStatus(422)->assertJsonValidationErrors(['email']);

        // Berhasil ubah email
        $this->app['auth']->forgetGuards();
        $warga = $this->makeWarga([
            'email' => 'lama@example.com',
            'email_verified_at' => now(),
        ]);
        $oldLink = URL::temporarySignedRoute('warga.email.verify', now()->addHours(24), [
            'id' => $warga->id,
            'hash' => sha1('lama@example.com'),
        ]);

        $res = $this->withToken($warga->createToken('t')->plainTextToken)
            ->putJson('/api/warga/email', [
                'email' => '  Baru@Example.COM ',
                'current_password' => 'password123',
            ]);

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.email', 'baru@example.com')
            ->assertJsonPath('data.email_verified', false)
            ->assertJsonPath('data.email_sent', true);

        $this->assertNull($warga->fresh()->email_verified_at);
        Mail::assertSent(VerifikasiEmailWarga::class, fn ($mail) => $mail->hasTo('baru@example.com'));

        // Tautan email lama tidak lagi memverifikasi
        $this->get($oldLink)->assertRedirect('/register?verifikasi=gagal');
        $this->assertNull($warga->fresh()->email_verified_at);
    }

    public function test_kegagalan_kirim_email_pada_kirim_ulang_dan_ubah_email(): void
    {
        // 1. kirim-ulang gagal kirim -> 503 JSON ramah
        $wargaResend = $this->makeWarga([
            'email' => 'gagal-resend@example.com',
            'email_verified_at' => null,
        ]);
        $pendingResend = Mockery::mock();
        $pendingResend->shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP kirim ulang gagal'));
        Mail::shouldReceive('to')->once()->with('gagal-resend@example.com')->andReturn($pendingResend);

        $this->withToken($wargaResend->createToken('t')->plainTextToken)
            ->postJson('/api/warga/email/kirim-ulang')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'error',
                'message' => 'Email belum dapat dikirim saat ini. Coba lagi beberapa saat lagi.',
            ]);

        // 2. ubah email gagal kirim -> email tetap tersimpan, balasan 200 dengan data.email_sent = false
        $this->app['auth']->forgetGuards();
        $wargaUbah = $this->makeWarga([
            'email' => 'lama-ubah@example.com',
            'email_verified_at' => now(),
        ]);
        $pendingUbah = Mockery::mock();
        $pendingUbah->shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP ubah email gagal'));
        Mail::shouldReceive('to')->once()->with('baru-gagal@example.com')->andReturn($pendingUbah);

        $this->withToken($wargaUbah->createToken('t')->plainTextToken)
            ->putJson('/api/warga/email', [
                'email' => 'baru-gagal@example.com',
                'current_password' => 'password123',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Email diperbarui, tetapi email verifikasi belum dapat dikirim. Gunakan tombol Kirim Ulang.')
            ->assertJsonPath('data.email', 'baru-gagal@example.com')
            ->assertJsonPath('data.email_verified', false)
            ->assertJsonPath('data.email_sent', false);

        $fresh = $wargaUbah->fresh();
        $this->assertSame('baru-gagal@example.com', $fresh->email);
        $this->assertNull($fresh->email_verified_at);
    }

    public function test_rate_limit_ubah_email_lima_kali_per_menit(): void
    {
        Mail::fake();
        $warga = $this->makeWarga([
            'email' => 'limit-awal@example.com',
            'email_verified_at' => now(),
        ]);
        $token = $warga->createToken('t')->plainTextToken;

        try {
            Carbon::setTestNow(Carbon::parse('2026-12-13 12:00:00'));

            for ($i = 1; $i <= 5; $i++) {
                $this->withToken($token)
                    ->putJson('/api/warga/email', [
                        'email' => "limit-{$i}@example.com",
                        'current_password' => 'password123',
                    ])->assertOk();
            }

            $this->withToken($token)
                ->putJson('/api/warga/email', [
                    'email' => 'limit-6@example.com',
                    'current_password' => 'password123',
                ])
                ->assertStatus(429)
                ->assertExactJson([
                    'status' => 'error',
                    'message' => 'Terlalu sering mengubah email. Coba lagi nanti.',
                ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_update_profil_tidak_mengubah_email_walau_dikirim(): void
    {
        $warga = $this->makeWarga([
            'email' => 'tetap@example.com',
            'email_verified_at' => now(),
        ]);
        $token = $warga->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/warga/profile', [
            'name' => 'Nama Diubah',
            'email' => 'berubah@example.com',
        ])->assertOk()->assertJsonPath('data.name', 'Nama Diubah');

        $fresh = $warga->fresh();
        $this->assertSame('tetap@example.com', $fresh->email);
        $this->assertNotNull($fresh->email_verified_at);
    }
}
