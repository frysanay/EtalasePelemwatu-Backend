<?php

namespace Tests\Unit;

use App\Services\MediaStorage;
use App\Support\VercelRuntime;
use Illuminate\Http\Request;
use Tests\TestCase;

class VercelRuntimeTest extends TestCase
{
    /** @var array<string, array{getenv: string|false, env: mixed, server: mixed}> */
    private array $originalEnv = [];

    /** @var array<string, mixed> */
    private array $originalServer = [];

    private const SERVER_KEYS = [
        'SCRIPT_NAME',
        'PHP_SELF',
        'ORIG_SCRIPT_NAME',
        'SCRIPT_FILENAME',
        'REQUEST_URI',
        'HTTP_HOST',
    ];

    private const MANAGED_KEYS = [
        'VERCEL',
        'VERCEL_URL',
        'VERCEL_PROJECT_PRODUCTION_URL',
        'APP_URL',
        'DB_URL',
        'DATABASE_URL',
        'POSTGRES_URL',
        'DB_CONNECTION',
        'DB_DATABASE',
        'DB_SSLMODE',
        'CACHE_STORE',
        'SESSION_DRIVER',
        'LOG_CHANNEL',
        'TRUSTED_PROXIES',
        'APP_CONFIG_CACHE',
        'APP_EVENTS_CACHE',
        'APP_PACKAGES_CACHE',
        'APP_ROUTES_CACHE',
        'APP_SERVICES_CACHE',
        'VIEW_COMPILED_PATH',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::MANAGED_KEYS as $key) {
            $this->originalEnv[$key] = [
                'getenv' => getenv($key),
                'env' => array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
                'server' => array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null,
            ];
            $this->unsetEnvVar($key);
        }

        foreach (self::SERVER_KEYS as $key) {
            $this->originalServer[$key] = array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $snapshot) {
            if ($snapshot['getenv'] === false) {
                putenv($key);
            } else {
                putenv($key.'='.$snapshot['getenv']);
            }

            if ($snapshot['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $snapshot['env'];
            }

            if ($snapshot['server'] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $snapshot['server'];
            }
        }

        foreach ($this->originalServer as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }

        parent::tearDown();
    }

    public function test_testing_environment_never_activates_vercel_mode(): void
    {
        $this->setEnvVar('VERCEL', '1');

        $this->assertFalse(VercelRuntime::isVercel());
        $this->assertSame(public_path('uploads'), MediaStorage::localDirectory());
    }

    public function test_database_url_maps_to_pgsql_and_app_url_uses_vercel_production_domain(): void
    {
        $this->setEnvVar('APP_URL', 'http://localhost:8000');
        $this->setEnvVar('VERCEL_PROJECT_PRODUCTION_URL', 'etalase-backend.vercel.app');
        $this->setEnvVar('DB_CONNECTION', 'sqlite');
        $this->setEnvVar('DATABASE_URL', 'postgresql://user:pass@ep-demo.ap-southeast-1.aws.neon.tech/neondb?sslmode=require');

        VercelRuntime::prepareEnvironment(createDirectories: false);

        $this->assertSame('https://etalase-backend.vercel.app', getenv('APP_URL'));
        $this->assertSame('pgsql', getenv('DB_CONNECTION'));
        $this->assertSame('require', getenv('DB_SSLMODE'));
        $this->assertSame('postgresql://user:pass@ep-demo.ap-southeast-1.aws.neon.tech/neondb?sslmode=require', getenv('DB_URL'));
        $this->assertSame('stderr', getenv('LOG_CHANNEL'));
        $this->assertSame('*', getenv('TRUSTED_PROXIES'));
    }

    public function test_postgres_url_maps_when_database_url_absent(): void
    {
        $this->setEnvVar('POSTGRES_URL', 'postgres://user:pass@db.example.com:5432/app');

        VercelRuntime::prepareEnvironment(createDirectories: false);

        $this->assertSame('pgsql', getenv('DB_CONNECTION'));
        $this->assertSame('postgres://user:pass@db.example.com:5432/app', getenv('DB_URL'));
    }

    public function test_missing_external_database_falls_back_to_tmp_sqlite_and_array_cache(): void
    {
        VercelRuntime::prepareEnvironment(createDirectories: false);

        $this->assertSame('sqlite', getenv('DB_CONNECTION'));
        $this->assertSame('/tmp/database.sqlite', getenv('DB_DATABASE'));
        $this->assertSame('array', getenv('CACHE_STORE'));
    }

    public function test_normalize_request_globals_preserves_api_prefix_from_vercel_entrypoint(): void
    {
        $_SERVER['SCRIPT_FILENAME'] = '/var/task/user/api/index.php';
        $_SERVER['SCRIPT_NAME'] = '/api/index.php';
        $_SERVER['PHP_SELF'] = '/api/index.php';
        $_SERVER['ORIG_SCRIPT_NAME'] = '/api/index.php';
        $_SERVER['REQUEST_URI'] = '/api/status';
        $_SERVER['HTTP_HOST'] = 'etalase-pelemwatu-backend.vercel.app';

        // Reproduksi bug sebelum normalisasi: Symfony menganggap '/api' adalah baseUrl
        $brokenRequest = Request::createFromGlobals();
        $this->assertSame('/api', $brokenRequest->getBaseUrl());
        $this->assertSame('/status', $brokenRequest->getPathInfo());

        VercelRuntime::normalizeRequestGlobals();

        $this->assertSame('/index.php', $_SERVER['SCRIPT_NAME']);
        $this->assertSame('/index.php', $_SERVER['PHP_SELF']);
        $this->assertSame('/index.php', $_SERVER['ORIG_SCRIPT_NAME']);

        $fixedRequest = Request::createFromGlobals();
        $this->assertSame('', $fixedRequest->getBaseUrl());
        $this->assertSame('/api/status', $fixedRequest->getPathInfo());
    }

    private function setEnvVar(string $key, string $value): void
    {
        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function unsetEnvVar(string $key): void
    {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
}
