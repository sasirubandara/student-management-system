<?php

use App\Services\ProductionSessionConfiguration;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || ! is_file(getenv('APP_CONFIG_CACHE') ?: '')) {
    fwrite(STDERR, "An isolated CI configuration cache is required.\n");

    exit(1);
}

$mode = $argv[1] ?? '';

if (! in_array($mode, ['valid', 'minimum', 'invalid-lifetime', 'invalid-cookie'], true)) {
    fwrite(STDERR, "Specify valid, minimum, invalid-lifetime or invalid-cookie cache verification mode.\n");

    exit(1);
}

require dirname(__DIR__, 3).'/vendor/autoload.php';

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

// Laravel's console exception renderer must not turn an uncaught failure into exit 0.
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, "Session cache verification failed: unexpected exception.\n");

    exit(1);
});

$check = static function (bool $condition, string $label): void {
    if (! $condition) {
        fwrite(STDERR, 'Session cache verification failed: '.$label."\n");

        exit(1);
    }
};

$check($app->configurationIsCached(), 'configuration cache is loaded');
$check(config('app.env') === 'production' && config('app.url') === 'https://student-management.example.test', 'synthetic production environment');
$check(config('cache.default') === 'array' && config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:', 'isolated service configuration');
$check(config('session.connection') === null && config('session.table') === 'sessions', 'isolated session table configuration');

Schema::create('sessions', function (Blueprint $table): void {
    $table->string('id')->primary();
    $table->unsignedBigInteger('user_id')->nullable();
    $table->string('ip_address', 45)->nullable();
    $table->text('user_agent')->nullable();
    $table->longText('payload');
    $table->integer('last_activity');
});

Route::get('/__cached-session-probe', function (Request $request) {
    $request->session()->put('probe', 'private-cached-session-payload');

    return response()->json(['started' => true]);
})->middleware('web');

$send = static function (string $path, string $method = 'GET') use ($kernel) {
    $request = Request::create('https://student-management.example.test'.$path, $method, [], [], [], [
        'REMOTE_ADDR' => '192.0.2.20',
        'HTTP_ACCEPT' => 'application/json',
    ]);

    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response;
};

$violations = $app->make(ProductionSessionConfiguration::class)->violations();

if (in_array($mode, ['valid', 'minimum'], true)) {
    $lifetime = $mode === 'minimum' ? 1 : 120;
    $check($violations === [], 'cached session policy is valid');
    $check(config('session.lifetime') === (string) $lifetime, 'canonical lifetime remains uncoerced in cache');
    $check(config('session.driver') === 'database' && config('session.encrypt') === true, 'cached storage policy');

    $response = $send('/__cached-session-probe');
    $check($response->getStatusCode() === 200, 'web session starts');
    $check(json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR) === ['started' => true], 'web probe reached');

    $cookies = [];
    foreach ($response->headers->getCookies() as $cookie) {
        $cookies[$cookie->getName()] = $cookie;
    }

    $cookie = $cookies['__Host-sms-ci-session'] ?? null;
    $check($cookie !== null, 'cached session cookie name');
    $check($cookie->isSecure() && $cookie->isHttpOnly() && $cookie->getDomain() === null && $cookie->getPath() === '/', 'secure host-only cookie attributes');
    $check($cookie->getSameSite() === 'strict', 'cached same-site policy');
    $check($mode === 'minimum' ? $cookie->getExpiresTime() === 0 : abs($cookie->getExpiresTime() - (time() + $lifetime * 60)) <= 2, 'cached cookie expiration');
    $check(isset($cookies['XSRF-TOKEN']) && $cookies['XSRF-TOKEN']->isSecure() && ! $cookies['XSRF-TOKEN']->isHttpOnly(), 'secure script-readable CSRF cookie');

    $payload = DB::table('sessions')->where('id', app('session.store')->getId())->value('payload');
    $check(is_string($payload), 'database session persisted');
    $decoded = base64_decode($payload, true);
    $check(is_string($decoded) && ! str_contains($decoded, 'private-cached-session-payload'), 'database payload encrypted');
    $check(str_contains(app('encrypter')->decrypt($decoded), 'private-cached-session-payload'), 'encrypted payload preserves session value');

    $handler = app('session.store')->getHandler();

    foreach ([-5, 5] as $offset) {
        $id = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $id,
            'payload' => base64_encode('idle-cache-marker'),
            'last_activity' => time() - ($lifetime * 60 + $offset),
        ]);

        $check($handler->read($id) === ($offset < 0 ? 'idle-cache-marker' : ''), 'cached server-side idle boundary');
    }
} else {
    $expected = $mode === 'invalid-lifetime'
        ? ['SESSION_LIFETIME']
        : ['SESSION_DRIVER', 'SESSION_SECURE_COOKIE', 'SESSION_COOKIE'];

    $check(array_keys($violations) === $expected, 'invalid cache retains expected policy labels');
    $check(! str_contains(implode(' ', $violations), 'private-cache-session-'), 'diagnostics are confidential');

    foreach ([
        ['/__cached-session-probe', 'GET'],
        ['/login', 'GET'],
        ['/dashboard', 'GET'],
        ['/login', 'POST'],
    ] as [$path, $method]) {
        $response = $send($path, $method);
        $check($response->getStatusCode() === 503, 'unsafe web session fails closed');
        $check(json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR) === ['message' => 'Service Unavailable.'], 'generic response body');
        $check($response->headers->getCookies() === [], 'no cookies for rejected request');
        $check(str_contains($response->headers->get('Cache-Control') ?? '', 'no-store'), 'rejection is not cacheable');
    }

    $response = $send('/up');
    $check($response->getStatusCode() === 200 && $response->headers->getCookies() === [], 'stateless health route preserved');

    $response = $send('/api/v1/auth/token', 'POST');
    $check($response->getStatusCode() === 422 && $response->headers->getCookies() === [], 'stateless API validation preserved');

    $response = $send('/api/v1/auth/me');
    $check($response->getStatusCode() === 401 && $response->headers->getCookies() === [], 'stateless API authentication preserved');

    $check(DB::table('sessions')->count() === 0, 'rejected requests do not persist sessions');
}

echo 'Cached session policy verification passed: '.$mode."\n";
