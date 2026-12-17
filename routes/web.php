<?php

use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\SitemapController;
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
