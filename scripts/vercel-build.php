<?php

declare(strict_types=1);

use App\Support\VercelRuntime;

require __DIR__.'/../vendor/autoload.php';

putenv('VERCEL=1');
$_ENV['VERCEL'] = '1';
$_SERVER['VERCEL'] = '1';

VercelRuntime::prepareEnvironment();

$dbUrl = $_SERVER['DB_URL'] ?? $_ENV['DB_URL'] ?? getenv('DB_URL');
if (! is_string($dbUrl) || trim($dbUrl) === '') {
    fwrite(STDOUT, "[vercel-build] DATABASE_URL / DB_URL belum diatur; migrasi database otomatis dilewati.\n");
    exit(0);
}

/**
 * Menjalankan perintah artisan dengan dukungan retry untuk cold-start database serverless (mis. Neon).
 */
function runArtisan(string $command, int $maxAttempts = 1): int
{
    $exitCode = 1;
    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        passthru('php '.escapeshellarg(__DIR__.'/../artisan').' '.$command, $exitCode);
        if ($exitCode === 0) {
            return 0;
        }
        if ($attempt < $maxAttempts) {
            fwrite(STDOUT, "[vercel-build] Menunggu database siap (percobaan {$attempt}/{$maxAttempts})...\n");
            sleep(2);
        }
    }

    return $exitCode;
}

fwrite(STDOUT, "[vercel-build] Menjalankan migrasi database Laravel...\n");
$migrateCode = runArtisan('migrate --force --no-interaction', 3);
if ($migrateCode !== 0) {
    fwrite(STDERR, "[vercel-build] Migrasi database gagal.\n");
    exit($migrateCode);
}

fwrite(STDOUT, "[vercel-build] Menjalankan DatabaseSeeder...\n");
$seedCode = runArtisan('db:seed --class=DatabaseSeeder --force --no-interaction', 1);
if ($seedCode !== 0) {
    fwrite(STDERR, "[vercel-build] DatabaseSeeder gagal.\n");
    exit($seedCode);
}

$seedDemo = strtolower((string) ($_SERVER['SEED_DEMO'] ?? $_ENV['SEED_DEMO'] ?? getenv('SEED_DEMO') ?: 'false'));
if ($seedDemo === 'true' || $seedDemo === '1') {
    fwrite(STDOUT, "[vercel-build] Menjalankan DemoPotensiSeeder...\n");
    $demoCode = runArtisan('db:seed --class=DemoPotensiSeeder --force --no-interaction', 1);
    if ($demoCode !== 0) {
        fwrite(STDERR, "[vercel-build] DemoPotensiSeeder gagal.\n");
        exit($demoCode);
    }
}

exit(0);
