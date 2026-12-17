<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureWargaEmailVerified
{
    /**
     * Pastikan akun warga sudah memverifikasi email sebelum memakai fitur penuh.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->role === 'warga' && $user->email_verified_at === null) {
            return response()->json([
                'status' => 'error',
                'code' => 'email_unverified',
                'message' => 'Verifikasi email Anda terlebih dahulu.',
            ], 403);
        }

        return $next($request);
    }
}
