<?php

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || ! is_file(getenv('APP_CONFIG_CACHE') ?: '')) {
    fwrite(STDERR, "An isolated CI configuration cache is required.\n");

    exit(1);
}

require dirname(__DIR__, 3).'/vendor/autoload.php';

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, "Cache throttle verification failed: unexpected exception.\n");

    exit(1);
});

$check = static function (bool $condition, string $label): void {
    if (! $condition) {
        fwrite(STDERR, 'Cache throttle verification failed: '.$label."\n");

        exit(1);
    }
};

$check($app->configurationIsCached(), 'configuration cache loaded');
$check(config('app.env') === 'production' && ! $app->runningUnitTests(), 'cached production runtime');
$check(config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:', 'isolated SQLite database');
$check(config('cache.default') === 'database' && config('cache.limiter') === 'database' && config('cache.prefix') === 'sms-cached-throttle:', 'cached database cache profile');
$check(config('cache.stores.database.connection') === null && config('cache.stores.database.lock_connection') === null, 'isolated cache and lock connections');
$check(! $app->resolved(RateLimiter::class) && DB::getConnections() === [], 'no eager limiter or database resolution');

$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

Schema::create('cache', function (Blueprint $table): void {
    $table->string('key')->primary();
    $table->mediumText('value');
    $table->bigInteger('expiration')->index();
});

Schema::create('cache_locks', function (Blueprint $table): void {
    $table->string('key')->primary();
    $table->string('owner');
    $table->bigInteger('expiration')->index();
});

$invocations = 0;
foreach (['login', 'api-token'] as $name) {
    Route::post('/__cached-throttle-'.$name, function () use (&$invocations) {
        $invocations++;

        return response()->json(['accepted' => true]);
    })->middleware('throttle:'.$name);
}

$send = static function (string $name, string $ip = '192.0.2.40') use ($kernel) {
    $request = Request::create('https://student-management.example.test/__cached-throttle-'.$name, 'POST', [
        'email' => 'private-cache-probe@example.test',
    ], [], [], [
        'REMOTE_ADDR' => $ip,
        'HTTP_ACCEPT' => 'application/json',
    ]);

    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response;
};

foreach (['login', 'api-token'] as $name) {
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $check($send($name)->getStatusCode() === 200, 'cached named admission succeeds');
    }

    $response = $send($name);
    $check($response->getStatusCode() === 429 && $response->headers->has('Retry-After'), 'cached named limit enforced');
}

$check($invocations === 10, 'throttled requests did not invoke the action');
$keys = DB::table('cache')->pluck('key');
$check($keys->isNotEmpty(), 'shared database quota records persisted');
foreach ($keys as $key) {
    $check(str_starts_with($key, 'sms-cached-throttle:') && ! str_contains($key, 'private-cache-probe'), 'cached namespace and identifier privacy');
}

// Deliberately remove the cache table only after checking that this process
// is using an isolated in-memory SQLite database.
Schema::drop('cache');
$response = $send('api-token', '192.0.2.41');
$check($response->getStatusCode() === 503 && $invocations === 10, 'cache outage blocks admission');
$check(json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR) === ['message' => 'Authentication temporarily unavailable.'], 'fixed outage response');
$check(str_contains((string) $response->headers->get('Cache-Control'), 'no-store'), 'outage response is not cacheable');

echo "Cached database authentication throttle verification passed.\n";
