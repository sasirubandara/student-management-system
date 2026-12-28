<?php

use App\Models\User;
use App\Services\ProductionConfigurationValidator;
use Dotenv\Dotenv;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\Process;
use Tests\Support\ProductionCacheFixture;
use Tests\Support\ProductionDatabaseFixture;
use Tests\Support\ProductionQueueFixture;
use Tests\Support\ProductionSessionFixture;
use Tests\Support\ProductionStorageFixture;

function runProductionCacheCheck(array $options = ['--require-production' => true]): array
{
    $cache = config('cache');
    $database = config('database');
    $connections = DB::getConnections();
    $resolved = [app()->resolved('cache'), app()->resolved('cache.store'), app()->resolved(RateLimiter::class)];

    $status = Artisan::call('security:check-production', $options);
    $output = Artisan::output();

    expect(config('cache'))->toBe($cache)
        ->and(config('database'))->toBe($database)
        ->and(DB::getConnections())->toBe($connections)
        ->and([app()->resolved('cache'), app()->resolved('cache.store'), app()->resolved(RateLimiter::class)])->toBe($resolved);

    return [$status, $output];
}

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.cipher' => 'AES-256-CBC',
        'app.previous_keys' => [],
        'app.url' => 'https://student-management.example.test',
        'security.transport.trusted_proxies' => [],
        'security.transport.trusted_hosts' => [],
        'security.headers.hsts.enabled' => false,
        'security.headers.hsts.max_age' => 31536000,
        'security.headers.hsts.include_subdomains' => false,
        ...ProductionSessionFixture::configuration(),
        ...ProductionDatabaseFixture::configuration(),
        ...ProductionCacheFixture::configuration(),
        ...ProductionQueueFixture::configuration(),
        ...ProductionStorageFixture::configuration(),
    ]);
});

afterEach(function (): void {
    config(['database.default' => 'sqlite']);
});

it('rejects unverified or non-shared production cache stores without disclosing their values', function (mixed $store): void {
    config(['cache.default' => $store]);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('CACHE_STORE')
        ->not->toContain('private-cache-config-marker')
        ->and(config('cache.default'))->toBe($store);
})->with([
    'process-local array' => ['array'],
    'node-local file' => ['file'],
    'unverified Redis backend' => ['redis'],
    'unverified Memcached backend' => ['memcached'],
    'unverified DynamoDB backend' => ['dynamodb'],
    'unverified filesystem storage' => ['storage'],
    'unverified Octane backend' => ['octane'],
    'failover to process-local cache' => ['failover'],
    'null cache driver' => ['null'],
    'unrecognized store' => ['private-cache-config-marker'],
    'missing default' => [null],
    'empty default' => [''],
    'array default' => [['database']],
    'boolean default' => [false],
    'case-variant alias' => ['DATABASE'],
]);

it('rejects an invalid database cache store configuration without resolving it', function (mixed $store): void {
    config(['cache.stores.database' => $store]);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('CACHE_STORE')
        ->not->toContain('private-cache-config-marker');
})->with([
    'missing database store' => [null],
    'unstructured database store' => ['private-cache-config-marker'],
    'boolean database store' => [true],
    'empty database store' => [[]],
    'database alias backed by array' => [['driver' => 'array']],
    'database alias backed by failover' => [['driver' => 'failover', 'stores' => ['array', 'database']]],
    'database driver array' => [['driver' => ['database']]],
]);

it('rejects authentication limiter overrides that do not use the validated shared cache store', function (mixed $store): void {
    config(['cache.limiter' => $store]);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('CACHE_LIMITER')
        ->not->toContain('private-cache-config-marker')
        ->and(config('cache.limiter'))->toBe($store);
})->with([
    'process-local limiter' => ['array'],
    'local file limiter' => ['file'],
    'unverified Redis limiter' => ['redis'],
    'unverified failover limiter' => ['failover'],
    'unknown limiter alias' => ['private-cache-config-marker'],
    'empty limiter alias' => [''],
    'whitespace limiter alias' => [' database'],
    'case-variant alias' => ['DATABASE'],
    'boolean limiter alias' => [false],
    'array limiter alias' => [['database']],
]);

it('rejects unsafe cache connection and migration table overrides', function (string $setting, string $label, mixed $value): void {
    $key = 'cache.stores.database.'.$setting;
    config([$key => $value]);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-cache-config-marker')
        ->and(config($key))->toBe($value);
})->with([
    'alternate cache database' => ['connection', 'DB_CACHE_CONNECTION', 'sqlite'],
    'unknown cache database' => ['connection', 'DB_CACHE_CONNECTION', 'private-cache-config-marker'],
    'empty cache database' => ['connection', 'DB_CACHE_CONNECTION', ''],
    'array cache database' => ['connection', 'DB_CACHE_CONNECTION', ['mysql']],
    'false cache database' => ['connection', 'DB_CACHE_CONNECTION', false],
    'alternate lock database' => ['lock_connection', 'DB_CACHE_LOCK_CONNECTION', 'sqlite'],
    'unknown lock database' => ['lock_connection', 'DB_CACHE_LOCK_CONNECTION', 'private-cache-config-marker'],
    'empty lock database' => ['lock_connection', 'DB_CACHE_LOCK_CONNECTION', ''],
    'array lock database' => ['lock_connection', 'DB_CACHE_LOCK_CONNECTION', ['mysql']],
    'false lock database' => ['lock_connection', 'DB_CACHE_LOCK_CONNECTION', false],
    'unverified cache table' => ['table', 'DB_CACHE_TABLE', 'custom_cache'],
    'session table as cache' => ['table', 'DB_CACHE_TABLE', 'sessions'],
    'malformed cache table' => ['table', 'DB_CACHE_TABLE', 'cache;private-cache-config-marker'],
    'missing cache table' => ['table', 'DB_CACHE_TABLE', null],
    'array cache table' => ['table', 'DB_CACHE_TABLE', ['cache']],
    'empty cache table' => ['table', 'DB_CACHE_TABLE', ''],
    'unverified lock table' => ['lock_table', 'DB_CACHE_LOCK_TABLE', 'custom_locks'],
    'cache table as lock table' => ['lock_table', 'DB_CACHE_LOCK_TABLE', 'cache'],
    'malformed lock table' => ['lock_table', 'DB_CACHE_LOCK_TABLE', 'cache_locks;private-cache-config-marker'],
    'array lock table' => ['lock_table', 'DB_CACHE_LOCK_TABLE', ['cache_locks']],
    'empty lock table' => ['lock_table', 'DB_CACHE_LOCK_TABLE', ''],
]);

it('requires a bounded canonical deployment cache namespace', function (mixed $prefix): void {
    config(['cache.prefix' => $prefix]);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('CACHE_PREFIX')
        ->not->toContain('private-cache-config-marker')
        ->and(config('cache.prefix'))->toBe($prefix);
})->with([
    'missing prefix' => [null],
    'empty prefix' => [''],
    'whitespace-only prefix' => [' '],
    'boolean prefix' => [true],
    'array prefix' => [['sms-prod:']],
    'numeric prefix' => [123],
    'one-character prefix' => ['a'],
    'missing namespace separator' => ['sms-production'],
    'leading separator' => [':sms-prod:'],
    'uppercase prefix' => ['SMS-PROD:'],
    'leading whitespace' => [' sms-prod:'],
    'trailing whitespace' => ['sms-prod: '],
    'embedded whitespace' => ['sms prod:'],
    'wildcard prefix' => ['sms*prod:'],
    'non-ASCII prefix' => ['sms-prod-é:'],
    'control-character prefix' => ["sms-prod:\n"],
    'credential-shaped prefix' => ['private-cache-config-marker@db.example.test:'],
    'oversized prefix' => [str_repeat('p', 64).':'],
]);

it('requires explicit denial of object deserialization from cached values', function (mixed $classes): void {
    config(['cache.serializable_classes' => $classes]);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('CACHE_SERIALIZABLE_CLASSES')
        ->not->toContain('PrivateCacheConfigMarker')
        ->and(config('cache.serializable_classes'))->toBe($classes);
})->with([
    'allow arbitrary classes' => [true],
    'implicit policy' => [null],
    'string switch' => ['false'],
    'numeric switch' => [0],
    'empty allowlist instead of explicit denial' => [[]],
    'arbitrary class allowlist' => [['PrivateCacheConfigMarker']],
]);

it('reports multiple cache configuration violations using fixed labels without resolving a store', function (): void {
    config([
        'cache.default' => 'private-cache-config-marker',
        'cache.limiter' => 'private-cache-limiter-marker',
        'cache.prefix' => 'private-cache-prefix-marker@host',
        'cache.serializable_classes' => ['PrivateCacheClassMarker'],
        'cache.stores.database.connection' => 'private-cache-connection-marker',
        'cache.stores.database.lock_connection' => 'private-cache-lock-connection-marker',
        'cache.stores.database.table' => 'private-cache-table-marker',
        'cache.stores.database.lock_table' => 'private-cache-lock-table-marker',
    ]);

    [$status, $output] = runProductionCacheCheck();

    $labels = ['CACHE_STORE', 'CACHE_LIMITER', 'CACHE_PREFIX', 'CACHE_SERIALIZABLE_CLASSES', 'DB_CACHE_CONNECTION', 'DB_CACHE_LOCK_CONNECTION', 'DB_CACHE_TABLE', 'DB_CACHE_LOCK_TABLE'];
    expect($status)->toBe(1)
        ->and($output)->toContain(...$labels)
        ->not->toContain('private-cache-')
        ->not->toContain('PrivateCacheClassMarker');

    $violations = app(ProductionConfigurationValidator::class)->violations();

    expect(array_keys($violations))->toContain(...$labels)
        ->and(implode(' ', $violations))->not->toContain('private-cache-')
        ->not->toContain('PrivateCacheClassMarker');
});

it('accepts the supported database cache configuration without opening the synthetic MySQL connection', function (array $overrides): void {
    config($overrides);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe(0)
        ->and($output)->toContain('passed')
        ->not->toContain('sms-prod-campus-a:')
        ->not->toContain('synthetic-db-password-only!');
})->with([
    'default shared cache and limiter' => [[]],
    'explicit shared limiter' => [['cache.limiter' => 'database']],
    'explicit validated cache connection' => [['cache.stores.database.connection' => 'mysql']],
    'explicit validated lock connection' => [['cache.stores.database.lock_connection' => 'mysql']],
    'explicit migrated lock table' => [['cache.stores.database.lock_table' => 'cache_locks']],
    'hyphen-terminated namespace' => [['cache.prefix' => 'sms-production-']],
    'underscore namespace' => [['cache.prefix' => 'sms_prod_01_']],
    'maximum namespace' => [['cache.prefix' => str_repeat('a', 63).':']],
]);

it('preserves local and testing cache behavior without requiring a production cache profile', function (string $environment): void {
    config([
        'app.env' => $environment,
        'database.default' => 'sqlite',
        'cache.default' => 'array',
        'cache.prefix' => '',
        'cache.limiter' => 'array',
    ]);

    [$status, $output] = runProductionCacheCheck([]);

    expect($status)->toBe(0)
        ->and($output)->toContain('skipped')
        ->and(config('cache.default'))->toBe('array');
})->with(['local', 'testing']);

it('preserves explicit rate limiter environment values for validation rather than silently falling back', function (string $value, mixed $expected): void {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo json_encode(require "config/cache.php", JSON_THROW_ON_ERROR);'],
        base_path(),
        ['APP_ENV' => 'production', 'CACHE_STORE' => 'database', 'CACHE_PREFIX' => 'sms-prod-campus-a:', 'CACHE_LIMITER' => $value],
    );
    $process->mustRun();
    $resolved = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($resolved)->toHaveKey('limiter')
        ->and($resolved['limiter'])->toBe($expected);

    config(['cache.limiter' => $resolved['limiter']]);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe(in_array($expected, [null, 'database'], true) ? 0 : 1)
        ->and($output)->not->toContain('private-cache-config-marker');
})->with([
    'explicit database' => ['database', 'database'],
    'explicit null fallback' => ['null', null],
    'array override' => ['array', 'array'],
    'disabled flag' => ['false', false],
    'numeric override' => ['0', '0'],
    'blank override' => ['', ''],
    'unrecognized override' => ['private-cache-config-marker', 'private-cache-config-marker'],
]);

it('does not manufacture a production cache namespace from the application name when no prefix is supplied', function (): void {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo json_encode(require "config/cache.php", JSON_THROW_ON_ERROR);'],
        base_path(),
        ['APP_ENV' => 'production', 'APP_NAME' => 'Student Management System', 'CACHE_PREFIX' => false],
    );
    $process->mustRun();
    $resolved = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    config(['cache.prefix' => $resolved['prefix']]);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('CACHE_PREFIX');
});

it('retains the application-name cache prefix fallback in local development and testing', function (string $environment): void {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo json_encode(require "config/cache.php", JSON_THROW_ON_ERROR);'],
        base_path(),
        ['APP_ENV' => $environment, 'APP_NAME' => 'Student Management System', 'CACHE_PREFIX' => false],
    );
    $process->mustRun();
    $resolved = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($resolved['prefix'])->toBe('student-management-system-cache-');
})->with(['local', 'testing']);

it('provides an explicit production shared cache profile without assigning a deployment prefix', function (): void {
    $template = Dotenv::parse(file_get_contents(base_path('.env.production.example')));

    expect($template['CACHE_STORE'])->toBe('database')
        ->and($template)->toHaveKey('CACHE_LIMITER', 'database')
        ->and($template)->toHaveKey('CACHE_PREFIX', '');
});

/**
 * Exercise a fresh Artisan process so eager cache resolution cannot bypass
 * confidential configuration diagnostics. No real MySQL service is required.
 */
function freshProductionCachePreflight(array $overrides): array
{
    $cachePath = tempnam(sys_get_temp_dir(), 'sms-cache-preflight-');
    expect($cachePath)->toBeString();
    unlink($cachePath);

    try {
        $process = new Process(
            [PHP_BINARY, 'artisan', 'security:check-production', '--require-production', '--no-interaction'],
            base_path(),
            array_replace([
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
                'APP_PREVIOUS_KEYS' => '',
                'APP_URL' => 'https://student-management.example.test',
                'APP_CONFIG_CACHE' => $cachePath,
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => '127.0.0.1',
                'DB_PORT' => '3306',
                'DB_DATABASE' => 'student_management_ci',
                'DB_USERNAME' => 'sms_ci',
                'DB_PASSWORD' => 'synthetic-private-cache-db-password',
                'DB_URL' => '',
                'DB_SOCKET' => '',
                'CACHE_STORE' => 'database',
                'CACHE_LIMITER' => 'database',
                'CACHE_PREFIX' => 'sms-prod-campus-a:',
                'DB_CACHE_CONNECTION' => 'null',
                'DB_CACHE_TABLE' => 'cache',
                'DB_CACHE_LOCK_CONNECTION' => 'null',
                'DB_CACHE_LOCK_TABLE' => 'null',
                'SESSION_DRIVER' => 'database',
                'SESSION_CONNECTION' => 'null',
                'SESSION_LIFETIME' => '120',
                'SESSION_ENCRYPT' => 'true',
                'SESSION_SECURE_COOKIE' => 'true',
                'SESSION_HTTP_ONLY' => 'true',
                'SESSION_SAME_SITE' => 'lax',
                'SESSION_DOMAIN' => 'null',
                'SESSION_PATH' => '/',
                'SESSION_EXPIRE_ON_CLOSE' => 'false',
                'SESSION_PARTITIONED_COOKIE' => 'false',
                'SESSION_COOKIE' => 'sms-cache-preflight-session',
                'QUEUE_CONNECTION' => 'database',
                'DB_QUEUE_CONNECTION' => 'null',
                'DB_QUEUE_TABLE' => 'jobs',
                'DB_QUEUE' => 'default',
                'DB_QUEUE_RETRY_AFTER' => '90',
                'DB_QUEUE_AFTER_COMMIT' => 'true',
                'QUEUE_FAILED_DRIVER' => 'database-uuids',
                'MAIL_MAILER' => 'array',
                'LOG_CHANNEL' => 'stderr',
                'SECURITY_TRUSTED_PROXIES' => '',
                'SECURITY_TRUSTED_HOSTS' => '',
                'SECURITY_HSTS_ENABLED' => 'false',
                'SECURITY_HSTS_MAX_AGE' => '31536000',
                'SECURITY_HSTS_INCLUDE_SUBDOMAINS' => 'false',
            ], $overrides),
        );
        $process->run();

        return [$process->getExitCode(), $process->getOutput(), $process->getErrorOutput()];
    } finally {
        if (is_file($cachePath)) {
            unlink($cachePath);
        }
    }
}

it('returns confidential preflight diagnostics during a fresh application bootstrap for unsafe cache configuration', function (array $overrides, string $label): void {
    [$status, $output, $errors] = freshProductionCachePreflight($overrides);

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-cache-bootstrap-marker')
        ->not->toContain('synthetic-private-cache-db-password')
        ->not->toContain('SQLSTATE')
        ->and($errors)->not->toContain('private-cache-bootstrap-marker')
        ->not->toContain('synthetic-private-cache-db-password')
        ->not->toContain('InvalidArgumentException')
        ->not->toContain('SQLSTATE');
})->with([
    'unknown default cache store' => [['CACHE_STORE' => 'private-cache-bootstrap-marker'], 'CACHE_STORE'],
    'unknown default and implicit limiter' => [['CACHE_STORE' => 'private-cache-bootstrap-marker', 'CACHE_LIMITER' => 'null'], 'CACHE_STORE'],
    'unknown limiter store' => [['CACHE_LIMITER' => 'private-cache-bootstrap-marker'], 'CACHE_LIMITER'],
    'local-only default cache' => [['CACHE_STORE' => 'array'], 'CACHE_STORE'],
    'alternate database cache connection' => [['DB_CACHE_CONNECTION' => 'private-cache-bootstrap-marker'], 'DB_CACHE_CONNECTION'],
    'alternate database lock connection' => [['DB_CACHE_LOCK_CONNECTION' => 'private-cache-bootstrap-marker'], 'DB_CACHE_LOCK_CONNECTION'],
    'malformed namespace' => [['CACHE_PREFIX' => 'private-cache-bootstrap-marker@host'], 'CACHE_PREFIX'],
]);

it('passes a fresh configuration-only production database cache preflight without exposing connection credentials', function (): void {
    [$status, $output, $errors] = freshProductionCachePreflight([]);

    expect($status)->toBe(0)
        ->and($output)->toContain('passed')
        ->not->toContain('synthetic-private-cache-db-password')
        ->and($errors)->not->toContain('synthetic-private-cache-db-password');
});

/**
 * The following tests exercise actual SQLite database cache storage. This is
 * a runtime compatibility fixture, not an accepted production deployment.
 */
function useIsolatedDatabaseCache(): void
{
    config([
        'database.default' => 'sqlite',
        'cache.stores.database.connection' => 'sqlite',
        'cache.stores.database.lock_connection' => 'sqlite',
        'cache.stores.database.lock_table' => 'cache_locks',
    ]);
}

it('shares named authentication quotas across independent database cache repositories', function (string $name, string $otherName): void {
    useIsolatedDatabaseCache();
    $this->freezeSecond();

    $registered = app(RateLimiter::class);
    $callback = $registered->limiter($name);
    $otherCallback = $registered->limiter($otherName);
    expect($callback)->not->toBeNull()
        ->and($otherCallback)->not->toBeNull();

    $first = new RateLimiter((new CacheManager(app()))->store('database'));
    $second = new RateLimiter((new CacheManager(app()))->store('database'));

    foreach ([$first, $second] as $limiter) {
        $limiter->for($name, $callback);
        $limiter->for($otherName, $otherCallback);
    }

    Route::post('/__production-cache-probe', fn () => response()->json(['accepted' => true]))
        ->middleware('throttle:'.$name);
    Route::post('/__production-cache-other-probe', fn () => response()->json(['accepted' => true]))
        ->middleware('throttle:'.$otherName);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20']);
    $input = ['email' => 'private-cache-probe@example.test'];

    RateLimiterFacade::swap($first);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('https://student-management.example.test/__production-cache-probe', $input)->assertOk();
    }

    RateLimiterFacade::swap($second);
    $this->postJson('https://student-management.example.test/__production-cache-probe', $input)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', '60');

    $this->postJson('https://student-management.example.test/__production-cache-other-probe', $input)
        ->assertOk();

    $this->travel(60)->seconds();
    RateLimiterFacade::swap($first);
    $this->postJson('https://student-management.example.test/__production-cache-probe', $input)
        ->assertOk()
        ->assertHeader('X-RateLimit-Remaining', '4');

    $keys = DB::table('cache')->pluck('key');
    expect($keys)->not->toBeEmpty();
    foreach ($keys as $key) {
        expect($key)->toStartWith('sms-prod-campus-a:')
            ->not->toContain($input['email']);
    }
})->with([
    'web authentication' => ['login', 'api-token'],
    'REST API authentication' => ['api-token', 'login'],
]);

it('isolates database cache key and lock namespaces while sharing them within one deployment', function (): void {
    useIsolatedDatabaseCache();

    $first = (new CacheManager(app()))->store('database');
    $same = (new CacheManager(app()))->store('database');
    config(['cache.prefix' => 'sms-prod-campus-b:']);
    $other = (new CacheManager(app()))->store('database');

    $first->put('quota-probe', 5, 60);
    expect($same->get('quota-probe'))->toBe(5)
        ->and($other->get('quota-probe'))->toBeNull();

    $lock = $first->lock('lock-probe', 60);
    $competing = $same->lock('lock-probe', 60);
    $isolated = $other->lock('lock-probe', 60);

    expect($lock->get())->toBeTrue();

    try {
        expect($competing->get())->toBeFalse()
            ->and($isolated->get())->toBeTrue();
    } finally {
        $isolated->release();
        $lock->release();
    }
});

it('does not continue a throttled request when its shared database cache is unavailable', function (string $name): void {
    useIsolatedDatabaseCache();

    $callback = app(RateLimiter::class)->limiter($name);
    expect($callback)->not->toBeNull();

    config(['cache.stores.database.table' => 'unavailable_cache_probe']);
    $limiter = new RateLimiter((new CacheManager(app()))->store('database'));
    $limiter->for($name, $callback);
    RateLimiterFacade::swap($limiter);

    $invocations = 0;
    Route::post('/__production-cache-failure-probe', function () use (&$invocations) {
        $invocations++;

        return response()->json(['accepted' => true]);
    })->middleware('throttle:'.$name);

    Log::spy();

    $response = $this->postJson('https://student-management.example.test/__production-cache-failure-probe', [
        'email' => 'private-cache-probe@example.test',
    ])->assertStatus(503)
        ->assertExactJson(['message' => 'Authentication temporarily unavailable.'])
        ->assertDontSee('unavailable_cache_probe')
        ->assertDontSee('SQLSTATE');

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($invocations)->toBe(0);

    Log::shouldHaveReceived('warning')->with('Authentication rate limiter unavailable.', [
        'limiter' => $name,
        'stage' => 'admission',
    ])->once();
    Log::shouldNotHaveReceived('error');
})->with(['login', 'api-token']);

it('rejects store-level overrides that bypass centralized cache security policy', function (string $setting, string $label, mixed $value): void {
    $key = 'cache.stores.database.'.$setting;
    config([$key => $value]);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-cache-edge-marker')
        ->and(config($key))->toBe($value);
})->with([
    'different store namespace' => ['prefix', 'CACHE_PREFIX', 'private-cache-edge-marker:'],
    'empty store namespace' => ['prefix', 'CACHE_PREFIX', ''],
    'null store namespace' => ['prefix', 'CACHE_PREFIX', null],
    'same store namespace still creates a second source' => ['prefix', 'CACHE_PREFIX', 'sms-prod-campus-a:'],
    'object deserialization enabled' => ['serializable_classes', 'CACHE_SERIALIZABLE_CLASSES', true],
    'object deserialization allowlist' => ['serializable_classes', 'CACHE_SERIALIZABLE_CLASSES', ['private-cache-edge-marker']],
    'null object deserialization policy' => ['serializable_classes', 'CACHE_SERIALIZABLE_CLASSES', null],
    'duplicate deserialization policy' => ['serializable_classes', 'CACHE_SERIALIZABLE_CLASSES', false],
    'zero default lock timeout' => ['lock_timeout', 'DB_CACHE_LOCK_POLICY', 0],
    'arbitrary lock timeout' => ['lock_timeout', 'DB_CACHE_LOCK_POLICY', 'private-cache-edge-marker'],
    'disabled lock cleanup' => ['lock_lottery', 'DB_CACHE_LOCK_POLICY', [0, 100]],
    'malformed lock cleanup' => ['lock_lottery', 'DB_CACHE_LOCK_POLICY', 'private-cache-edge-marker'],
]);

it('rejects ambiguous namespace boundaries and accepts their canonical limits', function (string $prefix, bool $valid): void {
    config(['cache.prefix' => $prefix]);

    [$status, $output] = runProductionCacheCheck();

    expect($status)->toBe($valid ? 0 : 1)
        ->and($output)->not->toContain('private-cache-edge-marker');

    if (! $valid) {
        expect($output)->toContain('CACHE_PREFIX');
    }
})->with([
    'minimum bounded namespace' => ['ab:', true],
    'maximum bounded namespace' => [str_repeat('a', 63).':', true],
    'too short namespace' => ['a:', false],
    'repeated interior separator' => ['sms--prod:', false],
    'mixed adjacent separators' => ['sms-_prod:', false],
    'multiple terminal separators' => ['sms-prod::', false],
    'null-byte namespace' => ["private-cache-edge-marker\0:", false],
    'unicode lookalike namespace' => ['sms-prod－', false],
]);

it('preserves account quota expiry across independently resolved database-backed limiters', function (string $name): void {
    useIsolatedDatabaseCache();
    $this->freezeSecond();

    $callback = app(RateLimiter::class)->limiter($name);
    $first = new RateLimiter((new CacheManager(app()))->store('database'));
    $second = new RateLimiter((new CacheManager(app()))->store('database'));
    $first->for($name, $callback);
    $second->for($name, $callback);

    Route::post('/__production-cache-account-probe', fn () => response()->json(['accepted' => true]))
        ->middleware('throttle:'.$name);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.30']);
    $input = ['email' => 'private-cache-account@example.test'];
    RateLimiterFacade::swap($first);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('https://student-management.example.test/__production-cache-account-probe', $input)->assertOk();
    }

    $this->travel(60)->seconds();
    RateLimiterFacade::swap($second);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('https://student-management.example.test/__production-cache-account-probe', $input)->assertOk();
    }

    $this->travel(60)->seconds();
    RateLimiterFacade::swap($first);
    $this->postJson('https://student-management.example.test/__production-cache-account-probe', $input)
        ->assertTooManyRequests()
        ->assertHeader('X-RateLimit-Limit', '10')
        ->assertHeader('Retry-After', '480');

    $this->travel(479)->seconds();
    $this->postJson('https://student-management.example.test/__production-cache-account-probe', $input)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', '1');

    $this->travel(1)->second();
    RateLimiterFacade::swap($second);
    $this->postJson('https://student-management.example.test/__production-cache-account-probe', $input)
        ->assertOk()
        ->assertHeader('X-RateLimit-Remaining', '4');
})->with(['login', 'api-token']);

it('protects authentication from cache resolution errors without disclosing the configured values', function (string $key, string $value): void {
    useIsolatedDatabaseCache();
    config([$key => $value]);

    RateLimiterFacade::clearResolvedInstance(RateLimiter::class);
    app()->forgetInstance(RateLimiter::class);
    Log::spy();

    $invocations = 0;
    Route::post('/__production-cache-resolution-probe', function () use (&$invocations) {
        $invocations++;

        return response()->json(['accepted' => true]);
    })->middleware('throttle:login');

    $response = $this->postJson('https://student-management.example.test/__production-cache-resolution-probe')
        ->assertStatus(503)
        ->assertExactJson(['message' => 'Authentication temporarily unavailable.'])
        ->assertDontSee('private-cache-edge-marker');

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($invocations)->toBe(0);

    Log::shouldHaveReceived('warning')->with('Authentication rate limiter unavailable.', [
        'limiter' => 'login',
        'stage' => 'admission',
    ])->once();
    Log::shouldNotHaveReceived('error');
})->with([
    'unknown limiter store' => ['cache.limiter', 'private-cache-edge-marker'],
    'unknown database connection' => ['cache.stores.database.connection', 'private-cache-edge-marker'],
]);

/**
 * Inject a failure at a specific point in the native limiter lifecycle without
 * modifying the authentication policies or writing to a production backend.
 */
function installFailingAuthenticationLimiter(string $name, string $method): void
{
    $callback = app(RateLimiter::class)->limiter($name);
    $limiter = Mockery::mock(RateLimiter::class, [(new CacheManager(app()))->store('database')])->makePartial();
    $limiter->for($name, $callback);
    $limiter->shouldReceive($method)->andThrow(new RuntimeException('private-cache-edge-marker'));
    RateLimiterFacade::swap($limiter);
}

it('does not issue an API token if shared quota admission fails', function (string $method): void {
    useIsolatedDatabaseCache();
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('SyntheticPassword123!'),
    ]);
    installFailingAuthenticationLimiter('api-token', $method);
    Log::spy();

    $response = $this->postJson('https://student-management.example.test/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'SyntheticPassword123!',
    ])->assertStatus(503)
        ->assertExactJson(['message' => 'Authentication temporarily unavailable.'])
        ->assertJsonMissingPath('access_token')
        ->assertDontSee('private-cache-edge-marker');

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($user->tokens()->count())->toBe(0);

    Log::shouldHaveReceived('warning')->with('Authentication rate limiter unavailable.', [
        'limiter' => 'api-token',
        'stage' => 'admission',
    ])->once();
    Log::shouldNotHaveReceived('error');
})->with(['tooManyAttempts', 'hit']);

it('preserves a committed successful token response when only quota-header calculation fails', function (): void {
    useIsolatedDatabaseCache();
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('SyntheticPassword123!'),
    ]);
    installFailingAuthenticationLimiter('api-token', 'retriesLeft');
    Log::spy();

    $response = $this->postJson('https://student-management.example.test/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'SyntheticPassword123!',
    ])->assertCreated()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertHeaderMissing('X-RateLimit-Limit')
        ->assertHeaderMissing('X-RateLimit-Remaining')
        ->assertDontSee('private-cache-edge-marker');

    expect($response->json('access_token'))->toBeString()
        ->and($user->tokens()->count())->toBe(1)
        ->and(DB::table('cache')->count())->toBeGreaterThan(0);

    Log::shouldHaveReceived('warning')->with('Authentication rate limiter unavailable.', [
        'limiter' => 'api-token',
        'stage' => 'response_headers',
    ])->once();
    Log::shouldNotHaveReceived('error');
});

it('does not replace a completed login redirect when only quota-header calculation fails', function (): void {
    useIsolatedDatabaseCache();
    installFailingAuthenticationLimiter('login', 'retriesLeft');
    Log::spy();

    $invocations = 0;
    Route::post('/__production-cache-redirect-probe', function () use (&$invocations) {
        $invocations++;

        return redirect()->away('https://student-management.example.test/dashboard');
    })->middleware('throttle:login');

    $this->post('https://student-management.example.test/__production-cache-redirect-probe')
        ->assertRedirect('https://student-management.example.test/dashboard')
        ->assertHeaderMissing('X-RateLimit-Remaining');

    expect($invocations)->toBe(1);
    Log::shouldHaveReceived('warning')->with('Authentication rate limiter unavailable.', [
        'limiter' => 'login',
        'stage' => 'response_headers',
    ])->once();
});

it('keeps authentication blocked if the confidential diagnostic logger is unavailable', function (): void {
    useIsolatedDatabaseCache();
    installFailingAuthenticationLimiter('login', 'tooManyAttempts');
    Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('private-cache-logger-marker'));

    $invocations = 0;
    Route::post('/__production-cache-logging-probe', function () use (&$invocations) {
        $invocations++;

        return response()->json(['accepted' => true]);
    })->middleware('throttle:login');

    $this->post('https://student-management.example.test/__production-cache-logging-probe')
        ->assertStatus(503)
        ->assertSee('Authentication temporarily unavailable.')
        ->assertDontSee('private-cache-logger-marker');
    expect($invocations)->toBe(0);
});

it('does not misclassify an unrelated controller failure as a rate limiter outage', function (): void {
    useIsolatedDatabaseCache();
    Log::spy();

    Route::post('/__production-cache-controller-probe', function () {
        throw new RuntimeException('synthetic-controller-failure');
    })->middleware('throttle:login');

    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('https://student-management.example.test/__production-cache-controller-probe'))
        ->toThrow(RuntimeException::class, 'synthetic-controller-failure');

    Log::shouldNotHaveReceived('warning');
});

it('retains native exception behavior for non-production or unrelated throttles', function (string $environment, string $middleware): void {
    useIsolatedDatabaseCache();
    config(['app.env' => $environment]);
    $callback = app(RateLimiter::class)->limiter('login');
    config(['cache.stores.database.table' => 'unavailable_cache_probe']);
    $limiter = new RateLimiter((new CacheManager(app()))->store('database'));
    $limiter->for('login', $callback);
    RateLimiterFacade::swap($limiter);

    Route::post('/__production-cache-native-probe', fn () => response()->json(['accepted' => true]))
        ->middleware($middleware);

    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('https://student-management.example.test/__production-cache-native-probe'))
        ->toThrow(QueryException::class);
})->with([
    'testing named limit' => ['testing', 'throttle:login'],
    'production unrelated numeric limit' => ['production', 'throttle:5,1'],
]);
