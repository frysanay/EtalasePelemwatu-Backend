<?php

namespace App\Support;

class VercelRuntime
{
    /**
     * Memeriksa apakah aplikasi sedang berjalan di lingkungan Vercel (build atau serverless runtime).
     */
    public static function isVercel(): bool
    {
        $appEnv = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV');
        if ($appEnv === 'testing') {
            return false;
        }

        return ! empty($_SERVER['VERCEL'] ?? $_ENV['VERCEL'] ?? getenv('VERCEL'));
    }

    /**
     * Direktori storage Laravel yang dapat ditulisi pada serverless Vercel.
     */
    public static function storagePath(): string
    {
        return '/tmp/storage';
    }

    /**
     * Direktori sementara untuk unggahan media lokal pada Vercel ketika object storage eksternal tidak dipakai.
     */
    public static function uploadsPath(): string
    {
        return '/tmp/uploads';
    }

    /**
     * Mencegah Symfony/Laravel mengira '/api' sebagai base URL subfolder
     * ketika entrypoint serverless Vercel berada di api/index.php.
     */
    public static function normalizeRequestGlobals(): void
    {
        $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? '';
        $entryName = is_string($scriptFilename) && $scriptFilename !== ''
            ? basename(str_replace('\\', '/', $scriptFilename))
            : 'index.php';

        if ($entryName === '') {
            $entryName = 'index.php';
        }

        $rootScript = '/'.$entryName;
        $_SERVER['SCRIPT_NAME'] = $rootScript;
        $_SERVER['PHP_SELF'] = $rootScript;

        if (isset($_SERVER['ORIG_SCRIPT_NAME'])) {
            $_SERVER['ORIG_SCRIPT_NAME'] = $rootScript;
        }
    }

    /**
     * Menyiapkan direktori tulis di /tmp serta memetakan environment variable platform Vercel/Neon.
     */
    public static function prepareEnvironment(bool $createDirectories = true): void
    {
        if ($createDirectories) {
            self::ensureWritableDirectories();
        }

        self::setEnvIfEmpty('APP_CONFIG_CACHE', '/tmp/config.php');
        self::setEnvIfEmpty('APP_EVENTS_CACHE', '/tmp/events.php');
        self::setEnvIfEmpty('APP_PACKAGES_CACHE', '/tmp/packages.php');
        self::setEnvIfEmpty('APP_ROUTES_CACHE', '/tmp/routes.php');
        self::setEnvIfEmpty('APP_SERVICES_CACHE', '/tmp/services.php');
        self::setEnvIfEmpty('VIEW_COMPILED_PATH', '/tmp/storage/framework/views');
        self::setEnvIfEmpty('LOG_CHANNEL', 'stderr');
        self::setEnvIfEmpty('TRUSTED_PROXIES', '*');
        self::setEnvIfEmpty('SESSION_DRIVER', 'array');

        self::configureAppUrl();
        self::configureDatabase($createDirectories);
    }

    private static function ensureWritableDirectories(): void
    {
        $directories = [
            self::storagePath().'/framework/cache/data',
            self::storagePath().'/framework/sessions',
            self::storagePath().'/framework/views',
            self::storagePath().'/logs',
            self::storagePath().'/app/private',
            self::storagePath().'/app/public',
            self::storagePath().'/app/backups',
            self::uploadsPath(),
        ];

        foreach ($directories as $directory) {
            if (! is_dir($directory)) {
                @mkdir($directory, 0755, true);
            }
        }
    }

    private static function configureAppUrl(): void
    {
        $current = self::envValue('APP_URL');
        if ($current !== '' && ! in_array(rtrim($current, '/'), ['http://localhost', 'http://localhost:8000', 'http://127.0.0.1:8000'], true)) {
            return;
        }

        $host = self::envValue('VERCEL_PROJECT_PRODUCTION_URL') ?: self::envValue('VERCEL_URL');
        if ($host !== '') {
            $cleanHost = preg_replace('#^https?://#i', '', $host) ?: $host;
            self::setEnv('APP_URL', 'https://'.rtrim($cleanHost, '/'));
        }
    }

    private static function configureDatabase(bool $createDirectories = true): void
    {
        $dbUrl = self::envValue('DB_URL')
            ?: self::envValue('DATABASE_URL')
            ?: self::envValue('POSTGRES_URL');

        if ($dbUrl !== '') {
            self::setEnv('DB_URL', $dbUrl);

            $connection = self::envValue('DB_CONNECTION');
            if ($connection === '' || $connection === 'sqlite') {
                if (str_starts_with($dbUrl, 'postgres://') || str_starts_with($dbUrl, 'postgresql://')) {
                    self::setEnv('DB_CONNECTION', 'pgsql');
                    self::setEnvIfEmpty('DB_SSLMODE', 'require');
                } elseif (str_starts_with($dbUrl, 'mysql://') || str_starts_with($dbUrl, 'mariadb://')) {
                    self::setEnv('DB_CONNECTION', 'mysql');
                }
            } elseif ($connection === 'pgsql') {
                self::setEnvIfEmpty('DB_SSLMODE', 'require');
            }

            return;
        }

        $connection = self::envValue('DB_CONNECTION');
        if ($connection === '' || $connection === 'sqlite') {
            self::setEnvIfEmpty('DB_CONNECTION', 'sqlite');
            $sqlitePath = self::envValue('DB_DATABASE') ?: '/tmp/database.sqlite';
            self::setEnv('DB_DATABASE', $sqlitePath);
            if ($createDirectories && $sqlitePath !== ':memory:' && ! file_exists($sqlitePath)) {
                @touch($sqlitePath);
            }
            self::setEnvIfEmpty('CACHE_STORE', 'array');
        }
    }

    private static function envValue(string $key): string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }

    private static function setEnvIfEmpty(string $key, string $value): void
    {
        if (self::envValue($key) === '') {
            self::setEnv($key, $value);
        }
    }

    private static function setEnv(string $key, string $value): void
    {
        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
