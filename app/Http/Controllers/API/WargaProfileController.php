<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\OtpSandiWarga;
use App\Services\WargaPasswordOtpService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

class WargaProfileController extends Controller
{
    /**
     * Pastikan yang mengakses adalah warga.
     */
    private function requireWarga(Request $request)
    {
        $user = $request->user();
        if (! $user || $user->role !== 'warga') {
            return response()->json(['status' => 'error', 'message' => 'Akses ditolak.'], 403);
        }

        return null;
    }

    /**
     * GET /api/warga/profile
     * Ambil profil warga yang sedang login.
     */
    public function show(Request $request)
    {
        if ($deny = $this->requireWarga($request)) {
            return $deny;
        }

        $user = $request->user();

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
                'email_verified' => $user->email_verified_at !== null,
            ],
        ]);
    }

    /**
     * POST /api/warga/profile
     * Perbarui nama dan/atau nomor HP warga.
     */
    public function update(Request $request)
    {
        if ($deny = $this->requireWarga($request)) {
            return $deny;
        }

        $user = $request->user();

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => ['sometimes', 'required', 'string', 'regex:/^08[1-9][0-9]{7,10}$/', 'unique:users,phone,'.$user->id],
        ], [
            'phone.regex' => 'Nomor HP tidak valid. Contoh: 081234567890.',
            'phone.unique' => 'Nomor HP sudah dipakai akun lain.',
        ]);

        $user->fill($data)->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Profil berhasil diperbarui.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
            ],
        ]);
    }

    /**
     * POST /api/warga/password/send-otp
     * Kirim kode OTP 6 digit ke email terverifikasi warga sebelum mengubah kata sandi.
     */
    public function sendPasswordOtp(Request $request, WargaPasswordOtpService $otpService)
    {
        if ($deny = $this->requireWarga($request)) {
            return $deny;
        }

        $user = $request->user();
        if (empty($user->email) || $user->email_verified_at === null) {
            return response()->json([
                'status' => 'error',
                'code' => 'email_unverified',
                'message' => 'Verifikasi email Anda terlebih dahulu.',
            ], 403);
        }

        if ($otpService->inCooldown($user, WargaPasswordOtpService::PURPOSE_CHANGE)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Terlalu sering meminta kode OTP. Coba lagi nanti.',
            ], 429);
        }

        $otp = $otpService->issueOtp($user, WargaPasswordOtpService::PURPOSE_CHANGE);

        try {
            Mail::to($user->email)->send(new OtpSandiWarga($user, $otp, 'ubah'));
        } catch (Throwable $e) {
            $otpService->clearOtp($user, WargaPasswordOtpService::PURPOSE_CHANGE);
            report($e);

            return response()->json([
                'status' => 'error',
                'message' => 'Kode OTP belum dapat dikirim saat ini. Coba lagi beberapa saat lagi.',
            ], 503);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Kode OTP 6 digit telah dikirim ke email terdaftar Anda.',
            'data' => [
                'expires_in' => WargaPasswordOtpService::OTP_TTL_SECONDS,
                'email_masked' => WargaPasswordOtpService::maskEmail($user->email),
            ],
        ]);
    }

    /**
     * POST /api/warga/password/verify-otp
     * Verifikasi kode OTP 6 digit warga agar dapat masuk ke halaman ubah sandi.
     */
    public function verifyPasswordOtp(Request $request, WargaPasswordOtpService $otpService)
    {
        if ($deny = $this->requireWarga($request)) {
            return $deny;
        }

        $user = $request->user();
        if (empty($user->email) || $user->email_verified_at === null) {
            return response()->json([
                'status' => 'error',
                'code' => 'email_unverified',
                'message' => 'Verifikasi email Anda terlebih dahulu.',
            ], 403);
        }

        $data = $request->validate([
            'otp' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'otp.required' => 'Kode OTP wajib diisi.',
            'otp.regex' => 'Kode OTP harus berupa 6 digit angka.',
        ]);

        $grantToken = $otpService->verifyOtpAndIssueGrant(
            $user,
            WargaPasswordOtpService::PURPOSE_CHANGE,
            $data['otp']
        );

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
                'change_token' => $grantToken,
                'expires_in' => WargaPasswordOtpService::GRANT_TTL_SECONDS,
                'email_masked' => WargaPasswordOtpService::maskEmail($user->email),
            ],
        ]);
    }

    /**
     * PUT /api/warga/password
     * Ganti password warga setelah verifikasi OTP email.
     */
    public function changePassword(Request $request, WargaPasswordOtpService $otpService)
    {
        if ($deny = $this->requireWarga($request)) {
            return $deny;
        }

        $user = $request->user();

        $data = $request->validate([
            'change_token' => ['required', 'string'],
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ], [
            'change_token.required' => 'Verifikasi OTP wajib dilakukan sebelum mengubah password.',
            'current_password.required' => 'Password lama wajib diisi.',
            'password.required' => 'Password baru wajib diisi.',
            'password.min' => 'Password baru minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi password tidak cocok.',
        ]);

        if (! $otpService->peekGrant($data['change_token'], WargaPasswordOtpService::PURPOSE_CHANGE, $user->id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Verifikasi OTP tidak valid atau sudah kedaluwarsa. Silakan minta kode OTP baru.',
            ], 422);
        }

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Password lama tidak sesuai.'],
            ]);
        }

        $otpService->consumeGrant($data['change_token']);

        $user->password = Hash::make($data['password']);
        $user->must_change_password = false;
        $user->password_reset_requested_at = null;
        $user->save();

        // Cabut semua token lain
        $currentTokenId = null;
        $accessToken = $user->currentAccessToken();
        if ($accessToken && isset($accessToken->id)) {
            $currentTokenId = $accessToken->id;
        }

        if ($currentTokenId !== null) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        } else {
            $user->tokens()->delete();
        }

        event(new PasswordReset($user));

        return response()->json([
            'status' => 'success',
            'message' => 'Password berhasil diperbarui.',
        ]);
    }
}
