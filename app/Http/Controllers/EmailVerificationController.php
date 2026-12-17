<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EmailVerificationController extends Controller
{
    /**
     * Memverifikasi email akun warga dari tautan bertanda tangan.
     */
    public function verify(Request $request, $id, $hash): RedirectResponse
    {
        $frontendBase = rtrim((string) config('app.frontend_url', ''), '/');
        $target = fn (string $status): string => ($frontendBase !== '' ? $frontendBase : '').'/register?verifikasi='.$status;

        if (! $request->hasValidSignature()) {
            return redirect($target('gagal'));
        }

        $user = User::where('role', 'warga')->find($id);

        if (! $user || empty($user->email) || ! hash_equals(sha1($user->email), (string) $hash)) {
            return redirect($target('gagal'));
        }

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return redirect($target('berhasil'));
    }
}
