<?php

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || ! is_file(getenv('APP_CONFIG_CACHE') ?: '')) {
    fwrite(STDERR, "An isolated CI configuration cache is required.\n");

    exit(1);
}

$mode = $argv[1] ?? '';

if (! in_array($mode, ['valid', 'invalid', 'invalid-hsts', 'clear-hsts'], true)) {
    fwrite(STDERR, "Specify valid, invalid, invalid-hsts or clear-hsts cache verification mode.\n");

    exit(1);
}

require dirname(__DIR__, 3).'/vendor/autoload.php';

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$check = static function (bool $condition, string $label): void {
    if (! $condition) {
        fwrite(STDERR, 'Transport cache verification failed: '.$label."\n");

        exit(1);
    }
};

$check($app->configurationIsCached(), 'configuration cache is loaded');
$check(config('app.env') === 'production' && config('app.url') === 'https://student-management.example.test', 'synthetic production environment');
$check(config('cache.default') === 'array' && config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:', 'isolated service configuration');
$check(url('/__cached-https-signed') === 'https://student-management.example.test/__cached-https-signed', 'cached console URL generation');

Route::get('/__cached-transport-probe', function (Request $request) {
    return response()->json([
        'secure' => $request->isSecure(),
        'client_ip' => $request->ip(),
        'host' => $request->getHost(),
    ]);
});

Route::get('/__cached-https-signed', fn () => response()->json(['signed' => true]))
    ->middleware('signed')
    ->name('cached-https.signed');

Route::get('/__cached-https-probe', function (Request $request) {
    return response()->json([
        'secure' => $request->isSecure(),
        'url' => url('/__cached-https-signed'),
        'asset' => asset('build/transport-probe.css'),
        'signed' => URL::signedRoute('cached-https.signed'),
    ]);
});

Route::getRoutes()->refreshNameLookups();
URL::setRoutes(Route::getRoutes());

$send = static function (string $host, string $source, string $path = '/__cached-transport-probe', string $scheme = 'http') use ($kernel) {
    $request = Request::create($scheme.'://'.$host.$path, 'GET', [], [], [], [
        'REMOTE_ADDR' => $source,
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_FOR' => '192.0.2.50',
        'HTTP_X_FORWARDED_HOST' => 'private-forwarded.example.test',
    ]);

    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response;
};

if ($mode === 'valid') {
    $check(config('security.transport.trusted_proxies') === ['203.0.113.10', '2001:db8:abcd::/48'], 'cached proxy list');
    $check(config('security.transport.trusted_hosts') === ['portal.example.test'], 'cached host list');

    $response = $send('portal.example.test', '203.0.113.10');
    $check($response->getStatusCode() === 200, 'cached alias is accepted');
    $payload = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $check($payload === ['secure' => true, 'client_ip' => '192.0.2.50', 'host' => 'portal.example.test'], 'cached trust boundary governs request');
    $check($response->headers->get('Strict-Transport-Security') === 'max-age=300', 'cached HSTS policy');

    $response = $send('student-management.example.test', '192.0.2.20');
    $check($response->getStatusCode() === 200, 'direct client is accepted');
    $payload = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $check($payload === ['secure' => false, 'client_ip' => '192.0.2.20', 'host' => 'student-management.example.test'], 'untrusted client cannot spoof transport');
    $check(! $response->headers->has('Strict-Transport-Security'), 'untrusted HTTP has no HSTS');
} elseif ($mode === 'invalid') {
    $response = $send('student-management.example.test', '203.0.113.10');
    $check($response->getStatusCode() === 200, 'canonical host remains accepted');
    $payload = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $check($payload === ['secure' => false, 'client_ip' => '203.0.113.10', 'host' => 'student-management.example.test'], 'invalid cached proxy list fails closed');
    $check(! $response->headers->has('Strict-Transport-Security'), 'invalid cache cannot establish HTTPS');

    $response = $send('portal.example.test', '203.0.113.10');
    $check($response->getStatusCode() === 400, 'invalid cached alias list fails closed');
    $check(! $response->headers->has('Strict-Transport-Security'), 'rejected alias has no HSTS');
}

if ($mode !== 'invalid') {
    // First use the canonical fallback for HTTP, then verify the next secure
    // request returns to the actual approved alias in the same kernel.
    $response = $send('portal.example.test:8080', '192.0.2.20', '/__cached-https-probe');
    $check($response->getStatusCode() === 200, 'cached HTTP URL probe');
    $payload = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $check($payload['secure'] === false, 'generated HTTPS does not change HTTP transport');
    $check($payload['url'] === 'https://student-management.example.test/__cached-https-signed', 'canonical cached HTTPS URL');
    $check($payload['asset'] === 'https://student-management.example.test/build/transport-probe.css', 'canonical cached asset URL');
    $check(! $response->headers->has('Strict-Transport-Security'), 'HTTP response has no HSTS');

    $signed = $payload['signed'];
    $check(str_starts_with($signed, 'https://student-management.example.test/__cached-https-signed?'), 'canonical cached signed URL');
    $response = $send('student-management.example.test', '192.0.2.20', substr($signed, strlen('https://student-management.example.test')), 'https');
    $check($response->getStatusCode() === 200, 'cached signed URL validates on direct HTTPS');

    $response = $send('portal.example.test', '203.0.113.10', '/__cached-https-probe');
    $check($response->getStatusCode() === 200, 'cached HTTPS URL probe');
    $payload = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $check($payload['secure'] === true, 'trusted proxy establishes HTTPS');
    $check($payload['url'] === 'https://portal.example.test/__cached-https-signed', 'canonical URL override is reset');
    $check($payload['asset'] === 'https://portal.example.test/build/transport-probe.css', 'approved alias asset URL');

    $policy = match ($mode) {
        'valid' => 'max-age=300',
        'clear-hsts' => 'max-age=0',
        default => null,
    };

    $check($response->headers->get('Strict-Transport-Security') === $policy, 'cached HSTS policy cannot be overridden by runtime environment');
    echo "Cached HTTPS URL and HSTS verification passed.\n";
}

echo "Cached transport request verification passed.\n";
