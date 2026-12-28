<?php

use App\Http\Middleware\EnforceProductionCsrf;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ProductionSessionFixture;

if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || ! is_file(getenv('APP_CONFIG_CACHE') ?: '')) {
    fwrite(STDERR, "An isolated CI configuration cache is required.\n");

    exit(1);
}

require dirname(__DIR__, 3).'/vendor/autoload.php';

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, "CSRF cache verification failed: unexpected exception.\n");

    exit(1);
});

$check = static function (bool $condition, string $label): void {
    if (! $condition) {
        fwrite(STDERR, 'CSRF cache verification failed: '.$label."\n");

        exit(1);
    }
};

$origin = 'https://student-management.example.test';
$cookieName = '__Host-sms-ci-session';
$previousKey = str_repeat('p', 32);

$check($app->configurationIsCached(), 'configuration cache loaded');
$check(config('app.env') === 'production' && config('app.url') === $origin && ! $app->runningUnitTests(), 'cached production runtime without test bypass');
$check(config('cache.default') === 'array' && config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:', 'isolated service configuration');
$check(config('session.driver') === 'database' && config('session.connection') === null && config('session.table') === 'sessions', 'isolated database sessions');
$check(config('session.cookie') === $cookieName && config('session.secure') === true, 'cached cookie policy');
$check(in_array($previousKey, app('encrypter')->getPreviousKeys(), true), 'cached previous key configured');
$check(app(PreventRequestForgery::class) instanceof EnforceProductionCsrf, 'native middleware binding');

Schema::create('sessions', function (Blueprint $table): void {
    $table->string('id')->primary();
    $table->unsignedBigInteger('user_id')->nullable();
    $table->string('ip_address', 45)->nullable();
    $table->text('user_agent')->nullable();
    $table->longText('payload');
    $table->integer('last_activity');
});

$mutations = 0;

Route::get('/__cached-csrf-probe', function (Request $request) {
    return response()->json(['token' => $request->session()->token(), 'id' => $request->session()->getId()]);
})->middleware('web');

Route::post('/__cached-csrf-mutation', function () use (&$mutations) {
    $mutations++;

    return response()->json(['mutation' => true]);
})->middleware('web');

$send = static function (string $url, string $method = 'GET', array $data = [], array $cookies = [], array $server = []) use ($kernel) {
    ProductionSessionFixture::resetServices();

    $request = Request::create($url, $method, $data, $cookies, [], [
        'REMOTE_ADDR' => '192.0.2.20',
        'HTTP_ACCEPT' => 'application/json',
        ...$server,
    ]);

    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response;
};

$response = $send($origin.'/__cached-csrf-probe');
$check($response->getStatusCode() === 200, 'safe web request succeeds');
$body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
$token = $body['token'];
$id = $body['id'];
$check(is_string($token) && $token !== '' && is_string($id), 'session-bound token issued');

$cookies = [];
foreach ($response->headers->getCookies() as $cookie) {
    $cookies[$cookie->getName()] = $cookie->getValue();
}

$check(isset($cookies[$cookieName], $cookies['XSRF-TOKEN']), 'encrypted cookies emitted');
$browser = [$cookieName => $cookies[$cookieName]];
$xsrf = $cookies['XSRF-TOKEN'];
$target = $origin.'/__cached-csrf-mutation';

foreach ([
    [$target, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin'], 419],
    [$target.'?_token='.$token, [], [], 419],
    [$target, ['_token' => $token], ['HTTP_X_CSRF_TOKEN' => 'private-cache-csrf-marker'], 419],
    [$target, ['_token' => $token], ['HTTP_ORIGIN' => 'https://portal.example.test'], 403],
    [$target, ['_token' => $token], ['HTTP_REFERER' => 'https://private-cache-csrf-marker.example.test/form'], 403],
    ['http://student-management.example.test/__cached-csrf-mutation', ['_token' => $token], ['HTTP_X_FORWARDED_PROTO' => 'https'], 403],
] as [$url, $data, $server, $status]) {
    $response = $send($url, 'POST', $data, $browser, $server);
    $check($response->getStatusCode() === $status, 'cached rejection has expected status');
    $check(! str_contains($response->getContent(), $token) && ! str_contains($response->getContent(), 'private-cache-csrf-marker'), 'cached rejection is confidential');
    $check($mutations === 0, 'rejected mutation did not reach route');
}

$response = $send($target, 'POST', ['_token' => $token], $browser, [
    'HTTP_ORIGIN' => $origin,
    'HTTP_REFERER' => $origin.'/form',
    'HTTP_SEC_FETCH_SITE' => 'same-origin',
    'HTTP_X_CSRF_TOKEN' => $token,
    'HTTP_X_XSRF_TOKEN' => $xsrf,
]);
$check($response->getStatusCode() === 200 && $mutations === 1, 'matching token sources accepted under cached policy');

$oldEncrypter = new Encrypter($previousKey, 'AES-256-CBC');
$oldXsrf = $oldEncrypter->encrypt(CookieValuePrefix::create('XSRF-TOKEN', $previousKey).$token, false);
$response = $send($target, 'POST', [], $browser, ['HTTP_X_XSRF_TOKEN' => $oldXsrf]);
$check($response->getStatusCode() === 200 && $mutations === 2, 'cached previous-key XSRF token accepted');

$wrongXsrf = $oldEncrypter->encrypt(CookieValuePrefix::create($cookieName, $previousKey).$token, false);
$response = $send($target, 'POST', [], $browser, ['HTTP_X_XSRF_TOKEN' => $wrongXsrf]);
$check($response->getStatusCode() === 419 && $mutations === 2, 'cached previous-key token bound to cookie namespace');

$response = $send('http://student-management.example.test/__cached-csrf-mutation', 'POST', ['_token' => $token], $browser, [
    'REMOTE_ADDR' => '203.0.113.10',
    'HTTP_X_FORWARDED_PROTO' => 'https',
    'HTTP_ORIGIN' => $origin,
    'HTTP_SEC_FETCH_SITE' => 'same-origin',
]);
$check($response->getStatusCode() === 200 && $mutations === 3, 'cached trusted HTTPS proxy accepted');
$check($response->headers->get('Strict-Transport-Security') === 'max-age=300', 'trusted HTTPS response advertises configured HSTS');

$response = $send($origin.'/login', 'POST', [], $browser, ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
$check($response->getStatusCode() === 419 && ! str_contains($response->getContent(), $token), 'real login route retains mandatory CSRF under cached policy');

$response = $send($origin.'/api/v1/auth/token', 'POST');
$check($response->getStatusCode() === 422 && $response->headers->getCookies() === [], 'stateless API validation preserved');
$response = $send($origin.'/up');
$check($response->getStatusCode() === 200 && $response->headers->getCookies() === [], 'stateless health route preserved');
$check(DB::table('sessions')->where('id', $id)->exists(), 'valid session preserved across CSRF rejections');

echo "Cached production CSRF verification passed.\n";
