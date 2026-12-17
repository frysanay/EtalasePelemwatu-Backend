<?php

namespace Tests\Feature;

use App\Mail\OtpSandiWarga;
use App\Models\User;
use App\Services\WargaPasswordOtpService;
use Carbon\Carbon;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class WargaOtpPasswordTest extends TestCase
{
    use RefreshDatabase;

    private function expectedForgotResponse(): array
    {
        return [
            'status' => 'success',
            'message' => 'Jika akun ditemukan dan emailnya sudah terverifikasi, kode OTP 6 digit telah dikirim ke email terdaftar. Periksa kotak masuk dan folder spam.',
        ];
    }

    private function makeWarga(array $overrides = []): User
    {
        $verifiedAt = array_key_exists('email_verified_at', $overrides)
            ? $overrides['email_verified_at']
            : now();
        unset($overrides['email_verified_at']);

        $user = User::create(array_merge([
            'name' => 'Warga OTP',
            'email' => 'warga-'.uniqid('', true).'@example.com',
            'phone' => '0812'.str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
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
        $verifiedAt = array_key_exists('email_verified_at', $overrides)
            ? $overrides['email_verified_at']
            : now();
        unset($overrides['email_verified_at']);

        $user = User::create(array_merge([
            'name' => 'Admin Desa',
            'email' => 'admin-'.uniqid('', true).'@pelemwatu.desa.id',
            'phone' => '0811'.str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
            'password' => Hash::make('adminpass123'),
            'role' => 'admin',
        ], $overrides));

        if ($verifiedAt !== null) {
            $user->forceFill(['email_verified_at' => $verifiedAt])->save();
        }

        return $user;
    }

    // ─── Lupa Sandi OTP (Publik) ──────────────────────────────

    public function test_forgot_password_mengirim_otp_6_digit_via_email_atau_nomor_hp(): void
    {
        Mail::fake();

        $wargaEmail = $this->makeWarga(['email' => 'budi@example.com', 'phone' => '081234567801']);
        $wargaHp = $this->makeWarga(['email' => 'siti@example.com', 'phone' => '081234567802']);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->postJson('/api/warga/forgot-password', ['login' => '  BUDI@Example.COM '])
            ->assertOk()
            ->assertExactJson($this->expectedForgotResponse());

        Mail::assertSent(OtpSandiWarga::class, function (OtpSandiWarga $mail) use ($wargaEmail) {
            $mail->assertHasSubject('Kode OTP Atur Ulang Sandi Akun EtalasePelemwatu');
            $mail->assertSeeInHtml($wargaEmail->name);
            $mail->assertSeeInHtml($mail->otp);

            return $mail->hasTo('budi@example.com')
                && preg_match('/^\d{6}$/', $mail->otp) === 1
                && $mail->purpose === 'reset';
        });

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])
            ->postJson('/api/warga/forgot-password', ['login' => '+62 812-3456-7802'])
            ->assertOk()
            ->assertExactJson($this->expectedForgotResponse());

        Mail::assertSent(OtpSandiWarga::class, function (OtpSandiWarga $mail) use ($wargaHp) {
            return $mail->hasTo($wargaHp->email) && preg_match('/^\d{6}$/', $mail->otp) === 1;
        });
    }

    public function test_forgot_password_balasan_identik_dan_tidak_bocor_status_akun(): void
    {
        Mail::fake();

        $terverifikasi = $this->makeWarga(['email' => 'valid@example.com', 'phone' => '081234567810']);
        $admin = $this->makeAdmin(['email' => 'admin-otp@pelemwatu.desa.id', 'phone' => '081134567810']);
        $tanpaEmail = $this->makeWarga(['email' => null, 'phone' => '081234567811', 'email_verified_at' => null]);
        $belumVerif = $this->makeWarga([
            'email' => 'unverified@example.com',
            'phone' => '081234567812',
            'email_verified_at' => null,
        ]);

        $baseline = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
            ->postJson('/api/warga/forgot-password', ['login' => $terverifikasi->email])
            ->assertOk()
            ->assertExactJson($this->expectedForgotResponse());

        Mail::assertSentTimes(OtpSandiWarga::class, 1);

        $cases = [
            ['ip' => '192.0.2.21', 'login' => 'tidakada@example.com'],
            ['ip' => '192.0.2.22', 'login' => $admin->email],
            ['ip' => '192.0.2.23', 'login' => $tanpaEmail->phone],
            ['ip' => '192.0.2.24', 'login' => $belumVerif->email],
        ];

        foreach ($cases as $case) {
            $res = $this->withServerVariables(['REMOTE_ADDR' => $case['ip']])
                ->postJson('/api/warga/forgot-password', ['login' => $case['login']])
                ->assertOk()
                ->assertExactJson($this->expectedForgotResponse());

            $this->assertSame($baseline->getContent(), $res->getContent());
        }

        Mail::assertSentTimes(OtpSandiWarga::class, 1);
        $this->assertNull($terverifikasi->fresh()->password_reset_requested_at);
        $this->assertNull($admin->fresh()->password_reset_requested_at);
        $this->assertNull($tanpaEmail->fresh()->password_reset_requested_at);
        $this->assertNull($belumVerif->fresh()->password_reset_requested_at);
    }

    public function test_cooldown_60_detik_dan_rate_limit_normalisasi_pada_forgot_password(): void
    {
        $start = Carbon::parse('2026-12-13 10:00:00');

        try {
            Carbon::setTestNow($start);
            Mail::fake();

            $warga = $this->makeWarga(['email' => 'cooldown@example.com', 'phone' => '081234567830']);

            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.30'])
                ->postJson('/api/warga/forgot-password', ['login' => $warga->email])
                ->assertOk();
            Mail::assertSentTimes(OtpSandiWarga::class, 1);

            Carbon::setTestNow($start->copy()->addSeconds(30));
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.31'])
                ->postJson('/api/warga/forgot-password', ['login' => $warga->email])
                ->assertOk();
            Mail::assertSentTimes(OtpSandiWarga::class, 1);

            Carbon::setTestNow($start->copy()->addSeconds(61));
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.32'])
                ->postJson('/api/warga/forgot-password', ['login' => $warga->email])
                ->assertOk();
            Mail::assertSentTimes(OtpSandiWarga::class, 2);

            // Rate limit 3/jam per nomor HP lintas format (+62 & 08)
            $hp = '081234567839';
            $variants = ['081234567839', '+62 812-3456-7839', '6281234567839'];
            foreach ($variants as $idx => $variant) {
                $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.(40 + $idx)])
                    ->postJson('/api/warga/forgot-password', ['login' => $variant])
                    ->assertOk();
            }

            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.49'])
                ->postJson('/api/warga/forgot-password', ['login' => $hp])
                ->assertStatus(429)
                ->assertExactJson([
                    'status' => 'error',
                    'message' => 'Terlalu banyak permintaan. Coba lagi nanti.',
                ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_alur_lengkap_forgot_otp_verify_grant_dan_reset_password(): void
    {
        Event::fake([PasswordReset::class]);
        Mail::fake();

        $warga = $this->makeWarga([
            'email' => 'sukses-otp@example.com',
            'phone' => '081234567840',
        ]);
        $warga->createToken('sesi-lama-1');
        $warga->createToken('sesi-lama-2');

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->postJson('/api/warga/forgot-password', ['login' => $warga->email])
            ->assertOk();

        $otp = null;
        Mail::assertSent(OtpSandiWarga::class, function (OtpSandiWarga $mail) use (&$otp) {
            $otp = $mail->otp;

            return true;
        });

        // OTP salah tidak lolos
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.51'])
            ->postJson('/api/warga/forgot-password/verify-otp', [
                'login' => $warga->email,
                'otp' => $otp === '000000' ? '111111' : '000000',
            ])
            ->assertStatus(422)
            ->assertExactJson([
                'status' => 'error',
                'message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.',
            ]);

        // Verifikasi OTP valid -> terbitkan reset_token
        $verifyRes = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.52'])
            ->postJson('/api/warga/forgot-password/verify-otp', [
                'login' => $warga->phone,
                'otp' => $otp,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $resetToken = $verifyRes->json('data.reset_token');
        $this->assertNotEmpty($resetToken);

        // OTP bersifat sekali pakai
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.53'])
            ->postJson('/api/warga/forgot-password/verify-otp', [
                'login' => $warga->email,
                'otp' => $otp,
            ])
            ->assertStatus(422);

        // Cek grant valid untuk purpose forgot, gagal untuk purpose change
        $this->postJson('/api/warga/otp/check-grant', [
            'token' => $resetToken,
            'purpose' => 'forgot',
        ])->assertOk()->assertJsonPath('data.valid', true);

        $this->postJson('/api/warga/otp/check-grant', [
            'token' => $resetToken,
            'purpose' => 'change',
        ])->assertStatus(401);

        // Reset password dengan reset_token valid
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.54'])
            ->postJson('/api/warga/reset-password', [
                'reset_token' => $resetToken,
                'password' => 'sandiBaru123',
                'password_confirmation' => 'sandiBaru123',
            ])
            ->assertOk()
            ->assertExactJson([
                'status' => 'success',
                'message' => 'Sandi berhasil diubah. Silakan masuk dengan sandi baru.',
            ]);

        $fresh = $warga->fresh();
        $this->assertTrue(Hash::check('sandiBaru123', $fresh->password));
        $this->assertSame(0, $fresh->tokens()->count());
        Event::assertDispatched(PasswordReset::class, fn (PasswordReset $e) => $e->user->is($warga));

        // Login sandi lama ditolak, sandi baru diterima
        $this->postJson('/api/warga/login', [
            'login' => $warga->phone,
            'password' => 'password123',
        ])->assertStatus(401);

        $this->postJson('/api/warga/login', [
            'login' => $warga->email,
            'password' => 'sandiBaru123',
        ])->assertOk();

        // reset_token tidak dapat dipakai dua kali
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.55'])
            ->postJson('/api/warga/reset-password', [
                'reset_token' => $resetToken,
                'password' => 'sandiLain999',
                'password_confirmation' => 'sandiLain999',
            ])->assertStatus(422);
    }

    public function test_otp_kedaluwarsa_dan_batas_5_kali_salah_mengunci_kode_otp(): void
    {
        $start = Carbon::parse('2026-12-13 09:00:00');

        try {
            Carbon::setTestNow($start);
            Mail::fake();

            $warga = $this->makeWarga(['email' => 'bruteforce@example.com', 'phone' => '081234567850']);

            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.60'])
                ->postJson('/api/warga/forgot-password', ['login' => $warga->email])
                ->assertOk();

            $otp = null;
            Mail::assertSent(OtpSandiWarga::class, function (OtpSandiWarga $mail) use (&$otp) {
                $otp = $mail->otp;

                return true;
            });

            $wrongOtp = $otp === '999999' ? '888888' : '999999';
            for ($i = 1; $i <= WargaPasswordOtpService::MAX_ATTEMPTS; $i++) {
                $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.(60 + $i)])
                    ->postJson('/api/warga/forgot-password/verify-otp', [
                        'login' => $warga->email,
                        'otp' => $wrongOtp,
                    ])->assertStatus(422);
            }

            // Setelah 5 kali salah, OTP asli pun ikut hangus
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.70'])
                ->postJson('/api/warga/forgot-password/verify-otp', [
                    'login' => $warga->email,
                    'otp' => $otp,
                ])->assertStatus(422);

            // Uji OTP kedaluwarsa setelah 11 menit
            Carbon::setTestNow($start->copy()->addMinutes(2));
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.71'])
                ->postJson('/api/warga/forgot-password', ['login' => $warga->email])
                ->assertOk();

            $freshOtp = null;
            Mail::assertSent(OtpSandiWarga::class, function (OtpSandiWarga $mail) use (&$freshOtp) {
                $freshOtp = $mail->otp;

                return true;
            });

            Carbon::setTestNow($start->copy()->addMinutes(13));
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.72'])
                ->postJson('/api/warga/forgot-password/verify-otp', [
                    'login' => $warga->email,
                    'otp' => $freshOtp,
                ])->assertStatus(422);
        } finally {
            Carbon::setTestNow();
        }
    }

    // ─── Ubah Sandi Saat Login (Profil Warga) OTP ──────────────

    public function test_ubah_sandi_profil_wajib_verifikasi_otp_email_dulu(): void
    {
        Event::fake([PasswordReset::class]);
        Mail::fake();

        $warga = $this->makeWarga(['email' => 'profil-otp@example.com', 'phone' => '081234567860']);
        $otherDeviceToken = $warga->createToken('perangkat-lain')->accessToken;
        $activeToken = $warga->createToken('perangkat-aktif')->plainTextToken;

        // Tanpa change_token -> gagal validasi 422
        $this->withToken($activeToken)
            ->putJson('/api/warga/password', [
                'current_password' => 'password123',
                'password' => 'sandiBaru123',
                'password_confirmation' => 'sandiBaru123',
            ])->assertStatus(422)->assertJsonValidationErrors(['change_token']);

        // Minta OTP -> email terkirim
        $this->withToken($activeToken)
            ->postJson('/api/warga/password/send-otp')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $otp = null;
        Mail::assertSent(OtpSandiWarga::class, function (OtpSandiWarga $mail) use (&$otp, $warga) {
            $otp = $mail->otp;
            $mail->assertHasSubject('Kode OTP Ubah Sandi Akun EtalasePelemwatu');

            return $mail->hasTo($warga->email) && $mail->purpose === 'ubah';
        });

        // Panggil kirim OTP lagi dalam 1 menit -> ditolak 429
        $this->withToken($activeToken)
            ->postJson('/api/warga/password/send-otp')
            ->assertStatus(429);

        // Verifikasi OTP -> mendapat change_token
        $verifyRes = $this->withToken($activeToken)
            ->postJson('/api/warga/password/verify-otp', ['otp' => $otp])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $changeToken = $verifyRes->json('data.change_token');
        $this->assertNotEmpty($changeToken);

        // check-grant dengan token aktif -> valid
        $this->withToken($activeToken)
            ->postJson('/api/warga/otp/check-grant', [
                'token' => $changeToken,
                'purpose' => 'change',
            ])->assertOk()->assertJsonPath('data.valid', true);

        // Salah sandi lama -> 422 tanpa menghanguskan change_token
        $this->withToken($activeToken)
            ->putJson('/api/warga/password', [
                'change_token' => $changeToken,
                'current_password' => 'salah123',
                'password' => 'sandiBaru123',
                'password_confirmation' => 'sandiBaru123',
            ])->assertStatus(422)->assertJsonValidationErrors(['current_password']);

        // Simpan sandi baru berhasil -> token perangkat lain terhapus, perangkat aktif bertahan
        $this->withToken($activeToken)
            ->putJson('/api/warga/password', [
                'change_token' => $changeToken,
                'current_password' => 'password123',
                'password' => 'sandiBaru123',
                'password_confirmation' => 'sandiBaru123',
            ])->assertOk();

        $this->assertTrue(Hash::check('sandiBaru123', $warga->fresh()->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherDeviceToken->id]);
        $this->assertSame(1, $warga->tokens()->count());
        Event::assertDispatched(PasswordReset::class);

        // change_token tidak dapat dipakai dua kali
        $this->withToken($activeToken)
            ->putJson('/api/warga/password', [
                'change_token' => $changeToken,
                'current_password' => 'sandiBaru123',
                'password' => 'sandiLain999',
                'password_confirmation' => 'sandiLain999',
            ])->assertStatus(422);
    }

    public function test_kegagalan_kirim_otp_saat_ubah_sandi_membalas_503(): void
    {
        $warga = $this->makeWarga(['email' => 'smtp-err@example.com', 'phone' => '081234567870']);
        $token = $warga->createToken('aktif')->plainTextToken;

        $pending = Mockery::mock();
        $pending->shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP bermasalah'));
        Mail::shouldReceive('to')->once()->with('smtp-err@example.com')->andReturn($pending);

        $this->withToken($token)
            ->postJson('/api/warga/password/send-otp')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'error',
                'message' => 'Kode OTP belum dapat dikirim saat ini. Coba lagi beberapa saat lagi.',
            ]);
    }
}
