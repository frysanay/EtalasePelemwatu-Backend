<?php

use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\SitemapController;
use App\Services\MediaStorage;
use App\Support\VercelRuntime;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'status' => 'success',
        'service' => 'EtalasePelemwatu Backend API',
        'version' => '1.0.0',
        'health' => '/up',
        'api_status' => '/api/status',
    ]);
})->name('home');

Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');

Route::get('/verifikasi-email/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware('throttle:10,1')
    ->name('warga.email.verify');

Route::get('/uploads/{path}', function (string $path) {
    if (! VercelRuntime::isVercel() || str_contains($path, '..')) {
        abort(404);
    }

    $cleanSubPath = ltrim(str_replace('\\', '/', $path), '/');
    if ($cleanSubPath === '' || str_starts_with(basename($cleanSubPath), '.')) {
        abort(404);
    }

    $fullPath = MediaStorage::localDirectory().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $cleanSubPath);
    if (! is_file($fullPath)) {
        abort(404);
    }

    return response()->file($fullPath);
})->where('path', '.*')->name('uploads.vercel');
