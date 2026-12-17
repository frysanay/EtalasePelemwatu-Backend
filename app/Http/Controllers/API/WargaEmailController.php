<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\VerifikasiEmailWarga;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

class WargaEmailController extends Controller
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
     * POST /api/warga/email/kirim-ulang
     */
    public function kirimUlang(Request $request)
    {
        if ($err = $this->requireWarga($request)) {
            return $err;
        }

        $user = $request->user();

        if (empty($user->email)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tambahkan email terlebih dahulu.',
            ], 422);
        }

        if ($user->email_verified_at !== null) {
            return response()->json([
                'status' => 'success',
                'message' => 'Email Anda sudah terverifikasi.',
            ]);
        }

        try {
            Mail::to($user->email)->send(new VerifikasiEmailWarga($user));
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => 'error',
                'message' => 'Email belum dapat dikirim saat ini. Coba lagi beberapa saat lagi.',
            ], 503);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Email verifikasi telah dikirim. Periksa kotak masuk dan folder spam.',
        ]);
    }

    /**
     * PUT /api/warga/email
     */
    public function ubah(Request $request)
    {
        if ($err = $this->requireWarga($request)) {
            return $err;
        }

        $user = $request->user();

        if ($request->has('email') && is_string($request->input('email'))) {
            $request->merge([
                'email' => strtolower(trim($request->input('email'))),
            ]);
        }

        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:100', 'unique:users,email,'.$user->id],
            'current_password' => ['required', 'string'],
        ], [
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.max' => 'Email maksimal 100 karakter.',
            'email.unique' => 'Email sudah terdaftar.',
            'current_password.required' => 'Password saat ini wajib diisi.',
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Password saat ini salah.'],
            ]);
        }

        $user->forceFill([
            'email' => $data['email'],
            'email_verified_at' => null,
        ])->save();

        $emailSent = false;
        try {
            Mail::to($user->email)->send(new VerifikasiEmailWarga($user));
            $emailSent = true;
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => $emailSent
                ? 'Email berhasil diperbarui. Silakan verifikasi email baru Anda.'
                : 'Email diperbarui, tetapi email verifikasi belum dapat dikirim. Gunakan tombol Kirim Ulang.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
                'email_verified' => $user->email_verified_at !== null,
                'email_sent' => $emailSent,
            ],
        ]);
    }
}
