<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class WargaPasswordOtpService
{
    public const OTP_TTL_SECONDS = 600;      // 10 menit

    public const FORGOT_OTP_TTL_SECONDS = 300; // 5 menit

    public const COOLDOWN_SECONDS = 60;      // 60 detik jeda kirim ulang

    public const MAX_ATTEMPTS = 5;           // maks percobaan salah per OTP

    public const GRANT_TTL_SECONDS = 900;    // 15 menit masa berlaku sesi ubah sandi

    public const PURPOSE_FORGOT = 'forgot';

    public const PURPOSE_CHANGE = 'change';

    /**
     * Cek apakah user masih dalam masa jeda kirim ulang OTP.
     */
    public function inCooldown(User $user, string $purpose): bool
    {
        return $this->cooldownRemaining($user, $purpose) > 0;
    }

    /**
     * Hitung sisa detik cooldown (0 jika boleh meminta OTP baru).
     */
    public function cooldownRemaining(User $user, string $purpose): int
    {
        $record = Cache::get($this->otpCacheKey($user->id, $purpose));
        if (! is_array($record)) {
            return 0;
        }

        $now = now()->getTimestamp();
        if (($record['expires_at'] ?? 0) <= $now) {
            return 0;
        }

        return max(0, (int) ($record['cooldown_until'] ?? 0) - $now);
    }

    /**
     * Buat dan simpan hash kode OTP 6 digit baru untuk user & tujuan tertentu.
     */
    public function issueOtp(User $user, string $purpose, ?int $ttlSeconds = null): string
    {
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = now();
        $ttlSeconds ??= self::OTP_TTL_SECONDS;

        Cache::put($this->otpCacheKey($user->id, $purpose), [
            'otp_hash' => Hash::make($otp),
            'attempts' => 0,
            'expires_at' => $now->copy()->addSeconds($ttlSeconds)->getTimestamp(),
            'cooldown_until' => $now->copy()->addSeconds(self::COOLDOWN_SECONDS)->getTimestamp(),
        ], $now->copy()->addSeconds($ttlSeconds));

        return $otp;
    }

    /**
     * Batalkan OTP aktif namun tetap pertahankan cooldown pengiriman.
     */
    public function clearOtp(User $user, string $purpose): void
    {
        $key = $this->otpCacheKey($user->id, $purpose);
        $record = Cache::get($key);
        if (! is_array($record)) {
            return;
        }

        $expiresAt = (int) ($record['expires_at'] ?? 0);
        $remainingSeconds = $expiresAt - now()->getTimestamp();
        if ($remainingSeconds <= 0) {
            Cache::forget($key);

            return;
        }

        unset($record['otp_hash']);
        $record['attempts'] = self::MAX_ATTEMPTS;
        Cache::put($key, $record, now()->addSeconds($remainingSeconds));
    }

    /**
     * Verifikasi OTP 6 digit. Jika valid, hapus OTP dan terbitkan tiket sekali pakai.
     */
    public function verifyOtpAndIssueGrant(User $user, string $purpose, string $otp): ?string
    {
        $key = $this->otpCacheKey($user->id, $purpose);
        $record = Cache::get($key);
        if (! is_array($record)) {
            return null;
        }

        $now = now()->getTimestamp();
        if (($record['expires_at'] ?? 0) <= $now) {
            Cache::forget($key);

            return null;
        }

        $attempts = (int) ($record['attempts'] ?? 0);
        if ($attempts >= self::MAX_ATTEMPTS) {
            return null;
        }

        if (! Hash::check($otp, (string) ($record['otp_hash'] ?? ''))) {
            $attempts++;
            $remainingSeconds = max(1, (int) $record['expires_at'] - $now);
            $record['attempts'] = $attempts;
            Cache::put($key, $record, now()->addSeconds($remainingSeconds));

            return null;
        }

        Cache::forget($key);

        $grantToken = Str::random(64);
        $grantExpiresAt = now()->addSeconds(self::GRANT_TTL_SECONDS);

        Cache::put($this->grantCacheKey($grantToken), [
            'user_id' => $user->id,
            'purpose' => $purpose,
            'expires_at' => $grantExpiresAt->getTimestamp(),
        ], $grantExpiresAt);

        return $grantToken;
    }

    /**
     * Periksa validitas grant token tanpa menghapusnya.
     */
    public function peekGrant(string $grantToken, string $purpose, ?int $expectedUserId = null): ?int
    {
        if ($grantToken === '') {
            return null;
        }

        $key = $this->grantCacheKey($grantToken);
        $record = Cache::get($key);
        if (! is_array($record)) {
            return null;
        }

        if (($record['expires_at'] ?? 0) <= now()->getTimestamp()) {
            Cache::forget($key);

            return null;
        }

        if (($record['purpose'] ?? null) !== $purpose) {
            return null;
        }

        $userId = isset($record['user_id']) ? (int) $record['user_id'] : null;
        if (! $userId) {
            return null;
        }

        if ($expectedUserId !== null && $userId !== $expectedUserId) {
            return null;
        }

        return $userId;
    }

    /**
     * Hapus grant token setelah perubahan sandi selesai.
     */
    public function consumeGrant(string $grantToken): void
    {
        if ($grantToken !== '') {
            Cache::forget($this->grantCacheKey($grantToken));
        }
    }

    /**
     * Samarkan sebagian karakter email untuk ditampilkan di UI.
     */
    public static function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return $email;
        }

        [$local, $domain] = $parts;
        $visible = strlen($local) > 2 ? substr($local, 0, 2) : substr($local, 0, 1);

        return $visible.'***@'.$domain;
    }

    private function otpCacheKey(int $userId, string $purpose): string
    {
        return "warga_otp:{$purpose}:user:{$userId}";
    }

    private function grantCacheKey(string $grantToken): string
    {
        return 'warga_pw_grant:'.hash('sha256', $grantToken);
    }
}
