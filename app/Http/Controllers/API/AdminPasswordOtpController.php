<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\OtpSandiWarga;
use App\Models\User;
use App\Services\WargaPasswordOtpService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Throwable;

class AdminPasswordOtpController extends Controller
{
    private const PURPOSE = 'admin-forgot';

    public function sendOtp(Request $request, WargaPasswordOtpService $otpService)
    {
        $this->normalizeEmail($request);

        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
        ]);

        $user = User::query()
            ->where('role', 'admin')
            ->whereRaw('LOWER(email) = ?', [$data['email']])
            ->first();

        if ($user && ! $otpService->inCooldown($user, self::PURPOSE)) {
            $otp = $otpService->issueOtp(
                $user,
                self::PURPOSE,
                WargaPasswordOtpService::FORGOT_OTP_TTL_SECONDS,
            );

            try {
                Mail::to($user->email)->send(new OtpSandiWarga(
                    $user,
                    $otp,
                    'reset',
                    (int) (WargaPasswordOtpService::FORGOT_OTP_TTL_SECONDS / 60),
                ));
            } catch (Throwable $exception) {
                $otpService->clearOtp($user, self::PURPOSE);
                report($exception);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Jika email cocok dengan akun admin terdaftar, kode OTP akan dikirim ke alamat tersebut. Periksa kotak masuk dan folder spam.',
        ]);
    }

    public function verifyOtp(Request $request, WargaPasswordOtpService $otpService)
    {
        $this->normalizeEmail($request);

        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'otp' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'otp.required' => 'Kode OTP wajib diisi.',
            'otp.regex' => 'Kode OTP harus berupa 6 digit angka.',
        ]);

        $user = User::query()
            ->where('role', 'admin')
            ->whereRaw('LOWER(email) = ?', [$data['email']])
            ->first();

        $resetToken = $user
            ? $otpService->verifyOtpAndIssueGrant($user, self::PURPOSE, $data['otp'])
            : null;

        if (! $resetToken) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode OTP salah, sudah kedaluwarsa, atau tidak valid. Minta kode baru jika diperlukan.',
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Kode OTP berhasil diverifikasi.',
            'data' => [
                'reset_token' => $resetToken,
                'expires_in' => WargaPasswordOtpService::GRANT_TTL_SECONDS,
                'email_masked' => WargaPasswordOtpService::maskEmail($user->email),
            ],
        ]);
    }

    public function resetPassword(Request $request, WargaPasswordOtpService $otpService)
    {
        $data = $request->validate([
            'reset_token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ], [
            'reset_token.required' => 'Verifikasi OTP wajib dilakukan sebelum mengubah password.',
            'password.required' => 'Password baru wajib diisi.',
            'password.min' => 'Password minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi password tidak cocok.',
        ]);

        $userId = $otpService->peekGrant($data['reset_token'], self::PURPOSE);
        $user = $userId
            ? User::query()->where('role', 'admin')->find($userId)
            : null;

        if (! $user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sesi reset tidak valid atau telah kedaluwarsa. Silakan minta OTP kembali.',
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
            'message' => 'Password berhasil diperbarui. Silakan login dengan password baru.',
        ]);
    }

    private function normalizeEmail(Request $request): void
    {
        if (\is_string($request->input('email'))) {
            $request->merge([
                'email' => strtolower(trim($request->input('email'))),
            ]);
        }
    }
}
