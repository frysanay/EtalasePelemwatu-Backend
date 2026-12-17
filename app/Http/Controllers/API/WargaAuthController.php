<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\OtpSandiWarga;
use App\Mail\VerifikasiEmailWarga;
use App\Models\User;
use App\Services\WargaPasswordOtpService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class WargaAuthController extends Controller
{
    /**
     * POST /api/warga/register
     * Daftarkan akun warga baru. Auto-login: kembalikan token setelah registrasi.
     */
    public function register(Request $request)
    {
        if (! $this->verifyRecaptcha($request)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Verifikasi reCAPTCHA gagal. Silakan coba lagi.',
            ], 422);
        }

        if ($request->has('email') && is_string($request->input('email'))) {
            $request->merge([
                'email' => strtolower(trim($request->input('email'))),
            ]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:100', 'unique:users,email'],
            'phone' => ['required', 'regex:/^08[1-9][0-9]{7,10}$/', 'unique:users,phone'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'name.min' => 'Nama minimal 3 karakter.',
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.max' => 'Email maksimal 100 karakter.',
            'email.unique' => 'Email sudah terdaftar.',
            'phone.required' => 'Nomor HP wajib diisi.',
            'phone.regex' => 'Nomor HP tidak valid. Contoh: 08123456789.',
            'phone.unique' => 'Nomor HP ini sudah terdaftar.',
            'password.min' => 'Password minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi password tidak cocok.',
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'password' => Hash::make($data['password']),
            'role' => 'warga',
        ]);

        // Batasi maksimal 5 token aktif per user
        $excess = $user->tokens()->count() - 4;
        if ($excess > 0) {
            $ids = $user->tokens()->oldest()->limit($excess)->pluck('id');
            $user->tokens()->whereIn('id', $ids)->delete();
        }

        $token = $user->createToken('warga-token')->plainTextToken;

        $verificationSent = false;
        try {
            Mail::to($user->email)->send(new VerifikasiEmailWarga($user));
            $verificationSent = true;
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Akun berhasil dibuat.',
            'data' => [
                'token' => $token,
                'email_verification_sent' => $verificationSent,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'role' => $user->role,
                    'email_verified' => $user->email_verified_at !== null,
                ],
            ],
        ], 201);
    }

    /**
     * POST /api/warga/login
     * Login dengan nomor HP atau email.
     */
    public function login(Request $request)
    {
        if (! $this->verifyRecaptcha($request)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Verifikasi reCAPTCHA gagal. Silakan coba lagi.',
            ], 422);
        }

        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ], [
            'login.required' => 'Email atau nomor HP wajib diisi.',
            'password.required' => 'Password wajib diisi.',
        ]);

        $user = $this->findWargaByLogin($data['login']);

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Nomor HP/email atau password salah.',
            ], 401);
        }

        // Batasi maksimal 5 token aktif per user
        $excess = $user->tokens()->count() - 4;
        if ($excess > 0) {
            $ids = $user->tokens()->oldest()->limit($excess)->pluck('id');
            $user->tokens()->whereIn('id', $ids)->delete();
        }

        $token = $user->createToken('warga-token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'message' => 'Login berhasil.',
            'data' => [
                'token' => $token,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'role' => $user->role,
                    'email_verified' => $user->email_verified_at !== null,
                ],
            ],
        ]);
    }

    /**
     * POST /api/warga/forgot-password
     * Kirim kode OTP 6 digit ke email warga yang sudah terverifikasi.
     */
    public function forgotPassword(Request $request, WargaPasswordOtpService $otpService)
    {
        if (! $this->verifyRecaptcha($request)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Verifikasi reCAPTCHA gagal. Silakan coba lagi.',
            ], 422);
        }

        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
        ], [
            'login.required' => 'Email atau nomor HP wajib diisi.',
        ]);

        $user = $this->findWargaByLogin($data['login']);

        if ($user && ! empty($user->email) && $user->email_verified_at !== null) {
            if (! $otpService->inCooldown($user, WargaPasswordOtpService::PURPOSE_FORGOT)) {
                $otp = $otpService->issueOtp(
                    $user,
                    WargaPasswordOtpService::PURPOSE_FORGOT,
                    WargaPasswordOtpService::FORGOT_OTP_TTL_SECONDS,
                );
                try {
                    Mail::to($user->email)->send(new OtpSandiWarga(
                        $user,
                        $otp,
                        'reset',
                        (int) (WargaPasswordOtpService::FORGOT_OTP_TTL_SECONDS / 60),
                    ));
                } catch (Throwable $e) {
                    $otpService->clearOtp($user, WargaPasswordOtpService::PURPOSE_FORGOT);
                    report($e);
                }
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Jika akun ditemukan dan emailnya sudah terverifikasi, kode OTP 6 digit telah dikirim ke email terdaftar. Periksa kotak masuk dan folder spam.',
        ]);
    }

    /**
     * POST /api/warga/forgot-password/verify-otp
     * Verifikasi OTP 6 digit lalu terbitkan tiket sementara untuk masuk ke halaman ubah sandi.
     */
    public function verifyForgotOtp(Request $request, WargaPasswordOtpService $otpService)
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'otp' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'login.required' => 'Email atau nomor HP wajib diisi.',
            'otp.required' => 'Kode OTP wajib diisi.',
            'otp.regex' => 'Kode OTP harus berupa 6 digit angka.',
        ]);

        $user = $this->findWargaByLogin($data['login']);
        $grantToken = null;

        if ($user && ! empty($user->email) && $user->email_verified_at !== null) {
            $grantToken = $otpService->verifyOtpAndIssueGrant(
                $user,
                WargaPasswordOtpService::PURPOSE_FORGOT,
                $data['otp']
            );
        }

        if (! $grantToken) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.',
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Kode OTP terverifikasi. Silakan lanjutkan ke halaman ubah sandi.',
            'data' => [
                'reset_token' => $grantToken,
                'expires_in' => WargaPasswordOtpService::GRANT_TTL_SECONDS,
                'email_masked' => WargaPasswordOtpService::maskEmail($user->email),
            ],
        ]);
    }

    /**
     * POST /api/warga/reset-password
     * Simpan kata sandi baru memakai tiket hasil verifikasi OTP (tanpa login).
     */
    public function resetPassword(Request $request, WargaPasswordOtpService $otpService)
    {
        $data = $request->validate([
            'reset_token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ], [
            'reset_token.required' => 'Sesi verifikasi OTP wajib ada.',
            'password.required' => 'Password wajib diisi.',
            'password.min' => 'Password minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi password tidak cocok.',
        ]);

        $userId = $otpService->peekGrant($data['reset_token'], WargaPasswordOtpService::PURPOSE_FORGOT);
        $user = $userId ? User::where('role', 'warga')->find($userId) : null;

        if (! $user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sesi atur ulang sandi tidak valid atau sudah kedaluwarsa. Silakan ulangi verifikasi OTP.',
            ], 422);
        }

        $otpService->consumeGrant($data['reset_token']);

        $user->forceFill([
            'password' => Hash::make($data['password']),
            'must_change_password' => false,
            'password_reset_requested_at' => null,
        ])->save();

        $user->tokens()->delete();

        event(new PasswordReset($user));

        return response()->json([
            'status' => 'success',
            'message' => 'Sandi berhasil diubah. Silakan masuk dengan sandi baru.',
        ]);
    }

    /**
     * POST /api/warga/otp/check-grant
     * Validasi non-destruktif apakah tiket halaman ubah sandi masih aktif.
     */
    public function checkOtpGrant(Request $request, WargaPasswordOtpService $otpService)
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'purpose' => ['required', 'string', 'in:forgot,change'],
        ]);

        if ($data['purpose'] === WargaPasswordOtpService::PURPOSE_CHANGE) {
            $authUser = $request->user('sanctum');
            if (! $authUser || $authUser->role !== 'warga') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Sesi login warga tidak ditemukan atau telah berakhir.',
                ], 401);
            }

            $userId = $otpService->peekGrant(
                $data['token'],
                WargaPasswordOtpService::PURPOSE_CHANGE,
                $authUser->id
            );
            if (! $userId) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Sesi verifikasi OTP tidak valid atau sudah kedaluwarsa. Silakan minta kode OTP ulang.',
                ], 422);
            }

            return response()->json([
                'status' => 'success',
                'data' => [
                    'valid' => true,
                    'purpose' => WargaPasswordOtpService::PURPOSE_CHANGE,
                    'email_masked' => WargaPasswordOtpService::maskEmail((string) $authUser->email),
                ],
            ]);
        }

        $userId = $otpService->peekGrant($data['token'], WargaPasswordOtpService::PURPOSE_FORGOT);
        $user = $userId
            ? User::where('role', 'warga')->whereNotNull('email_verified_at')->find($userId)
            : null;

        if (! $user || empty($user->email)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sesi verifikasi OTP tidak valid atau sudah kedaluwarsa. Silakan ulangi verifikasi OTP.',
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'valid' => true,
                'purpose' => WargaPasswordOtpService::PURPOSE_FORGOT,
                'email_masked' => WargaPasswordOtpService::maskEmail($user->email),
            ],
        ]);
    }

    /**
     * Cari akun warga berdasarkan nomor HP atau email.
     */
    private function findWargaByLogin(string $login): ?User
    {
        $raw = trim($login);
        $cleaned = preg_replace('/[\s\-()]+/', '', $raw) ?? '';
        if (! str_contains($raw, '@') && preg_match('/^(08|\+?628)/', $cleaned)) {
            $phone = preg_replace('/^\+?62(?=8)/', '0', $cleaned) ?? $cleaned;

            return User::where('phone', $phone)->where('role', 'warga')->first();
        }

        return User::whereRaw('LOWER(email) = ?', [strtolower($raw)])
            ->where('role', 'warga')
            ->first();
    }

    /**
     * POST /api/warga/logout
     */
    public function logout(Request $request)
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['status' => 'success', 'message' => 'Logout berhasil.']);
    }

    /**
     * GET /api/warga/verify
     */
    public function verify(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'warga') {
            return response()->json(['status' => 'error', 'message' => 'Akses ditolak.'], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'role' => $user->role,
                    'email_verified' => $user->email_verified_at !== null,
                ],
            ],
        ]);
    }

    /**
     * Verifikasi token reCAPTCHA v2 ke server Google.
     * Mengembalikan true jika secret kosong (fitur nonaktif) atau jika Google mengonfirmasi success.
     * Fail closed: jika Google tidak bisa dihubungi atau terjadi error, kembalikan false.
     */
    private function verifyRecaptcha(Request $request): bool
    {
        $secret = config('services.recaptcha.secret');

        if (empty($secret)) {
            return true;
        }

        $token = $request->input('recaptcha_token', '');

        if (empty($token)) {
            return false;
        }

        try {
            $response = Http::asForm()->timeout(5)->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => $secret,
                'response' => $token,
                'remoteip' => $request->ip(),
            ]);

            return $response->json('success') === true;
        } catch (Throwable) {
            return false;
        }
    }
}
