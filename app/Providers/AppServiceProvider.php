<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Rate limiter login: dibatasi per email (lowercase) + IP, 5 percobaan/menit.
        // Kunci per-email memastikan throttle email A tidak memblokir email B dari IP yang sama.
        RateLimiter::for('login', function (Request $request) {
            $email = $request->input('email', '');
            $key = strtolower(is_string($email) ? $email : '').'|'.$request->ip();

            return Limit::perMinute(5)
                ->by($key)
                ->response(function () {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Terlalu banyak percobaan login. Coba lagi nanti.',
                    ], 429);
                });
        });

        RateLimiter::for('admin-password-otp', function (Request $request) {
            $response = function () {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Terlalu banyak permintaan OTP. Coba lagi nanti.',
                ], 429);
            };
            $rawEmail = $request->input('email', '');
            $email = \is_string($rawEmail) ? strtolower(trim($rawEmail)) : '';

            return [
                Limit::perMinute(5)
                    ->by('ip:'.$request->ip())
                    ->response($response),
                Limit::perHour(3)
                    ->by('email:'.($email !== '' ? $email : $request->ip()))
                    ->response($response),
            ];
        });

        RateLimiter::for('admin-otp-verify', function (Request $request) {
            return Limit::perMinute(10)
                ->by('ip:'.$request->ip())
                ->response(function () {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Terlalu banyak percobaan verifikasi OTP. Coba lagi nanti.',
                    ], 429);
                });
        });

        RateLimiter::for('admin-password-reset', function (Request $request) {
            return Limit::perMinute(10)
                ->by('ip:'.$request->ip())
                ->response(function () {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Terlalu banyak percobaan reset password. Coba lagi nanti.',
                    ], 429);
                });
        });

        // Rate limiter login warga: dibatasi per login (email/HP) + IP, 5 percobaan/menit.
        RateLimiter::for('warga-login', function (Request $request) {
            $login = $request->input('login', '');
            $key = strtolower(is_string($login) ? $login : '').'|'.$request->ip();

            return Limit::perMinute(5)
                ->by($key)
                ->response(function () {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Terlalu banyak percobaan login. Coba lagi nanti.',
                    ], 429);
                });
        });

        RateLimiter::for('warga-forgot', function (Request $request) {
            $response = function () {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Terlalu banyak permintaan. Coba lagi nanti.',
                ], 429);
            };

            $raw = trim((string) $request->input('login', ''));
            $cleaned = preg_replace('/[\s\-()]+/', '', $raw) ?? '';
            if (! str_contains($raw, '@') && preg_match('/^(08|\+?628)/', $cleaned)) {
                $normalizedLogin = preg_replace('/^\+?62(?=8)/', '0', $cleaned) ?? $cleaned;
            } else {
                $normalizedLogin = strtolower($raw);
            }

            return [
                Limit::perMinute(5)
                    ->by('ip:'.$request->ip())
                    ->response($response),
                Limit::perHour(3)
                    ->by('login:'.$normalizedLogin)
                    ->response($response),
            ];
        });

        RateLimiter::for('warga-reset', function (Request $request) {
            return Limit::perMinute(10)
                ->by('ip:'.$request->ip())
                ->response(function () {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Terlalu banyak percobaan. Coba lagi nanti.',
                    ], 429);
                });
        });

        RateLimiter::for('warga-email', function (Request $request) {
            $response = function () {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Terlalu sering meminta email. Coba lagi nanti.',
                ], 429);
            };

            $by = 'uid:'.($request->user()?->id ?: $request->ip());

            return [
                Limit::perMinute(1)
                    ->by($by)
                    ->response($response),
                Limit::perHour(6)
                    ->by($by)
                    ->response($response),
            ];
        });

        RateLimiter::for('warga-email-ubah', function (Request $request) {
            return Limit::perMinute(5)
                ->by('uid:'.($request->user()?->id ?: $request->ip()))
                ->response(function () {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Terlalu sering mengubah email. Coba lagi nanti.',
                    ], 429);
                });
        });

        RateLimiter::for('warga-otp-verify', function (Request $request) {
            return Limit::perMinute(10)
                ->by('ip:'.$request->ip())
                ->response(function () {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Terlalu banyak percobaan verifikasi OTP. Coba lagi nanti.',
                    ], 429);
                });
        });

        RateLimiter::for('warga-password-otp', function (Request $request) {
            $response = function () {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Terlalu sering meminta kode OTP. Coba lagi nanti.',
                ], 429);
            };

            $by = 'uid:'.($request->user()?->id ?: $request->ip());

            return [
                Limit::perMinute(1)
                    ->by($by)
                    ->response($response),
                Limit::perHour(6)
                    ->by($by)
                    ->response($response),
            ];
        });
    }
}
