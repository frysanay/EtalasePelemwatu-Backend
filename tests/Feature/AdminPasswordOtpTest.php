<?php

namespace Tests\Feature;

use App\Mail\OtpSandiWarga;
use App\Models\User;
use App\Services\WargaPasswordOtpService;
use Carbon\Carbon;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AdminPasswordOtpTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(string $email = 'admin@example.com'): User
    {
        return User::create([
            'name' => 'Administrator Desa',
            'email' => $email,
            'password' => Hash::make('password-lama-123'),
            'role' => 'admin',
        ]);
    }

    private function expectedForgotResponse(): array
    {
        return [
            'status' => 'success',
            'message' => 'Jika email cocok dengan akun admin terdaftar, kode OTP akan dikirim ke alamat tersebut. Periksa kotak masuk dan folder spam.',
        ];
    }

    public function test_request_otp_uses_generic_response_hash_and_sixty_second_resend_delay(): void
    {
        $start = Carbon::parse('2026-12-14 08:00:00');

        try {
            Carbon::setTestNow($start);
            Mail::fake();

            $admin = $this->makeAdmin('admin-otp@example.com');
            $firstResponse = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
                ->postJson('/api/admin/password/forgot-otp', ['email' => ' ADMIN-OTP@Example.com '])
                ->assertOk()
                ->assertExactJson($this->expectedForgotResponse());

            $otp = null;
            Mail::assertSent(OtpSandiWarga::class, function (OtpSandiWarga $mail) use (&$otp, $admin) {
                $otp = $mail->otp;

                return $mail->hasTo($admin->email)
                    && $mail->expiresInMinutes === 5
                    && preg_match('/^\d{6}$/', $mail->otp) === 1;
            });

            $record = Cache::get('warga_otp:admin-forgot:user:'.$admin->getKey());
            $this->assertIsArray($record);
            $this->assertNotSame($otp, $record['otp_hash']);
            $this->assertTrue(Hash::check($otp, $record['otp_hash']));
            $this->assertSame(
                $start->copy()->addSeconds(WargaPasswordOtpService::FORGOT_OTP_TTL_SECONDS)->getTimestamp(),
                $record['expires_at'],
            );

            Carbon::setTestNow($start->copy()->addSeconds(30));
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])
                ->postJson('/api/admin/password/forgot-otp', ['email' => $admin->email])
                ->assertOk()
                ->assertExactJson($this->expectedForgotResponse());
            Mail::assertSentTimes(OtpSandiWarga::class, 1);

            $warga = User::create([
                'name' => 'Warga',
                'email' => 'warga@example.com',
                'password' => Hash::make('password-lama-123'),
                'role' => 'warga',
            ]);

            foreach ([
                ['ip' => '192.0.2.12', 'email' => 'tidak-ada@example.com'],
                ['ip' => '192.0.2.13', 'email' => $warga->email],
            ] as $case) {
                $response = $this->withServerVariables(['REMOTE_ADDR' => $case['ip']])
                    ->postJson('/api/admin/password/forgot-otp', ['email' => $case['email']])
                    ->assertOk()
                    ->assertExactJson($this->expectedForgotResponse());

                $this->assertSame($firstResponse->getContent(), $response->getContent());
            }

            Carbon::setTestNow($start->copy()->addSeconds(61));
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.14'])
                ->postJson('/api/admin/password/forgot-otp', ['email' => $admin->email])
                ->assertOk();
            Mail::assertSentTimes(OtpSandiWarga::class, 2);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_admin_can_reset_password_only_after_verification_and_reset_grant_is_one_time(): void
    {
        Event::fake([PasswordReset::class]);
        Mail::fake();

        $admin = $this->makeAdmin('admin-reset@example.com');
        $admin->createToken('old-device');

        $this->postJson('/api/admin/password/forgot-otp', ['email' => $admin->email])
            ->assertOk()
            ->assertExactJson($this->expectedForgotResponse());

        $otp = null;
        Mail::assertSent(OtpSandiWarga::class, function (OtpSandiWarga $mail) use (&$otp) {
            $otp = $mail->otp;

            return true;
        });

        $this->postJson('/api/admin/password/reset', [
            'reset_token' => 'not-a-valid-grant',
            'password' => 'password-baru-123',
            'password_confirmation' => 'password-baru-123',
        ])->assertStatus(422);
        $this->assertTrue(Hash::check('password-lama-123', $admin->fresh()->password));

        $verification = $this->postJson('/api/admin/password/verify-otp', [
            'email' => $admin->email,
            'otp' => $otp,
        ])->assertOk()
            ->assertJsonPath('status', 'success');

        $resetToken = $verification->json('data.reset_token');
        $this->assertNotEmpty($resetToken);

        $this->postJson('/api/admin/password/reset', [
            'reset_token' => $resetToken,
            'password' => 'password-baru-123',
            'password_confirmation' => 'password-baru-123',
        ])->assertOk()
            ->assertJsonPath('status', 'success');

        $freshAdmin = $admin->fresh();
        $this->assertTrue(Hash::check('password-baru-123', $freshAdmin->password));
        $this->assertSame(0, $freshAdmin->tokens()->count());
        Event::assertDispatched(
            PasswordReset::class,
            fn (PasswordReset $event) => $event->user->getAuthIdentifier() === $admin->getAuthIdentifier(),
        );

        $this->postJson('/api/admin/password/reset', [
            'reset_token' => $resetToken,
            'password' => 'password-lain-123',
            'password_confirmation' => 'password-lain-123',
        ])->assertStatus(422);

        $this->postJson('/api/login', [
            'email' => $admin->email,
            'password' => 'password-lama-123',
        ])->assertUnauthorized();
        $this->postJson('/api/login', [
            'email' => $admin->email,
            'password' => 'password-baru-123',
        ])->assertOk();
    }

    public function test_mail_failure_keeps_generic_response_and_preserves_resend_cooldown(): void
    {
        $admin = $this->makeAdmin('admin-mail-failure@example.com');
        $pendingMail = Mockery::mock();
        $pendingMail->shouldReceive('send')
            ->once()
            ->andThrow(new RuntimeException('SMTP unavailable'));
        Mail::shouldReceive('to')
            ->once()
            ->with($admin->email)
            ->andReturn($pendingMail);

        $firstResponse = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.30'])
            ->postJson('/api/admin/password/forgot-otp', ['email' => $admin->email])
            ->assertOk()
            ->assertExactJson($this->expectedForgotResponse());

        $record = Cache::get('warga_otp:admin-forgot:user:'.$admin->getKey());
        $this->assertIsArray($record);
        $this->assertArrayNotHasKey('otp_hash', $record);
        $this->assertGreaterThan(
            0,
            app(WargaPasswordOtpService::class)->cooldownRemaining($admin, 'admin-forgot'),
        );

        $secondResponse = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.31'])
            ->postJson('/api/admin/password/forgot-otp', ['email' => $admin->email])
            ->assertOk()
            ->assertExactJson($this->expectedForgotResponse());

        $this->assertSame($firstResponse->getContent(), $secondResponse->getContent());
    }

    public function test_admin_otp_expires_and_five_failed_attempts_keep_resend_cooldown(): void
    {
        $start = Carbon::parse('2026-12-14 09:00:00');

        try {
            Carbon::setTestNow($start);
            Mail::fake();

            $admin = $this->makeAdmin('admin-expiry@example.com');
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
                ->postJson('/api/admin/password/forgot-otp', ['email' => $admin->email])
                ->assertOk();

            $otp = null;
            Mail::assertSent(OtpSandiWarga::class, function (OtpSandiWarga $mail) use (&$otp) {
                $otp = $mail->otp;

                return true;
            });

            $wrongOtp = $otp === '000000' ? '000001' : '000000';
            for ($attempt = 0; $attempt < WargaPasswordOtpService::MAX_ATTEMPTS; $attempt++) {
                $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.21'])
                    ->postJson('/api/admin/password/verify-otp', [
                        'email' => $admin->email,
                        'otp' => $wrongOtp,
                    ])->assertStatus(422);
            }

            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.21'])
                ->postJson('/api/admin/password/verify-otp', [
                    'email' => $admin->email,
                    'otp' => $otp,
                ])->assertStatus(422);

            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.22'])
                ->postJson('/api/admin/password/forgot-otp', ['email' => $admin->email])
                ->assertOk()
                ->assertExactJson($this->expectedForgotResponse());
            Mail::assertSentTimes(OtpSandiWarga::class, 1);

            Carbon::setTestNow($start->copy()->addSeconds(WargaPasswordOtpService::COOLDOWN_SECONDS + 1));
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.23'])
                ->postJson('/api/admin/password/forgot-otp', ['email' => $admin->email])
                ->assertOk();
            Mail::assertSentTimes(OtpSandiWarga::class, 2);

            $latestOtp = Mail::sent(OtpSandiWarga::class)->last()->otp;
            Carbon::setTestNow($start->copy()->addSeconds(
                WargaPasswordOtpService::COOLDOWN_SECONDS + 1 + WargaPasswordOtpService::FORGOT_OTP_TTL_SECONDS,
            ));

            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.24'])
                ->postJson('/api/admin/password/verify-otp', [
                    'email' => $admin->email,
                    'otp' => $latestOtp,
                ])->assertStatus(422);
        } finally {
            Carbon::setTestNow();
        }
    }
}
