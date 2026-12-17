<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CheckMaintenanceMode
{
    public const SETTING_KEY = 'maintenance_mode';

    public const CACHE_KEY = 'maintenance_mode';

    public static function isEnabled(): bool
    {
        try {
            return Cache::remember(static::CACHE_KEY, 60, function () {
                return Setting::get(static::SETTING_KEY) === '1';
            });
        } catch (Throwable) {
            return false;
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! static::isEnabled()) {
            return $next($request);
        }

        if ($this->isExcluded($request)) {
            return $next($request);
        }

        $renderJson = $request->is('api/*')
            || $request->expectsJson()
            || ! view()->exists('errors.503');

        $response = $renderJson
            ? response()->json([
                'status' => 'error',
                'message' => 'Website sedang dalam pemeliharaan. Silakan coba lagi nanti.',
            ], 503)
            : response()->view('errors.503', [], 503);

        $response->headers->set('Retry-After', '600');

        return $response;
    }

    private function isExcluded(Request $request): bool
    {
        if ($request->is('admin', 'admin.html', 'login', 'login.html', 'up', 'api/login', 'api/status', 'api/settings/logo')) {
            return true;
        }

        try {
            $plain = $request->bearerToken();
            $token = $plain ? PersonalAccessToken::findToken($plain) : null;

            return $token?->tokenable?->role === 'admin';
        } catch (Throwable) {
            return false;
        }
    }
}
