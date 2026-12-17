<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CheckMaintenanceMode;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class MaintenanceController extends Controller
{
    public function show()
    {
        $enabled = Setting::get(CheckMaintenanceMode::SETTING_KEY) === '1';

        return response()->json([
            'status' => 'success',
            'data' => ['enabled' => $enabled],
        ]);
    }

    public function update(Request $request)
    {
        $request->validate([
            'enabled' => ['required', 'boolean'],
        ], [
            'enabled.required' => 'Parameter enabled wajib diisi.',
            'enabled.boolean' => 'Parameter enabled harus berupa boolean.',
        ]);

        $enabled = (bool) $request->input('enabled');

        Setting::set(CheckMaintenanceMode::SETTING_KEY, $enabled ? '1' : '0');
        Cache::forget(CheckMaintenanceMode::CACHE_KEY);

        return response()->json([
            'status' => 'success',
            'message' => $enabled
                ? 'Mode maintenance diaktifkan.'
                : 'Mode maintenance dinonaktifkan.',
            'data' => ['enabled' => $enabled],
        ]);
    }
}
