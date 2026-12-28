<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Monolog\LogRecord;
use Symfony\Component\HttpFoundation\JsonResponse;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

function requireExceptionCacheCondition(bool $condition, string $check): void
{
    if (! $condition) {
        fwrite(STDERR, "Cached exception verification failed: {$check}.\n");
        exit(1);
    }
}

$expectedDebug = ($argv[1] ?? '') === 'debug';
requireExceptionCacheCondition($app->configurationIsCached(), 'configuration cache');
requireExceptionCacheCondition($app->routesAreCached(), 'route cache');
requireExceptionCacheCondition(config('app.env') === 'production', 'production environment');
requireExceptionCacheCondition(config('app.debug') === $expectedDebug, 'cached debug setting');

Route::get('/api/v1/__exception-cache-probe', function (): never {
    throw new RuntimeException('synthetic-exception-cache-marker');
});
Route::get('/__exception-cache-probe', function (): never {
    throw new RuntimeException('synthetic-html-cache-marker');
});
Route::get('/api/v1/__exception-response-cache-probe', function (): never {
    throw new HttpResponseException(new JsonResponse(['message' => 'synthetic-prebuilt-cache-marker'], 503, [
        'Retry-After' => '60',
        'X-Private-Debug' => 'synthetic-header-cache-marker',
    ]));
});
Route::get('/api/v1/__exception-validation-cache-probe', function (): never {
    throw ValidationException::withMessages(['email' => ['The email field is required.']]);
});

$origin = config('app.url');

foreach ([
    ['GET', '/api/v1/__exception-cache-probe', 500, true],
    ['GET', '/__exception-cache-probe', 500, false],
    ['HEAD', '/__exception-cache-probe', 500, false],
    ['GET', '/api/v1/__exception-response-cache-probe', 503, true],
    ['GET', '/api/v1/__exception-validation-cache-probe', 422, true],
    ['GET', '/api/v1/__missing-exception-cache-marker', 404, true],
] as [$method, $path, $status, $json]) {
    $request = Request::create($origin.$path, $method);
    $response = $kernel->handle($request);
    $body = $response->getContent();

    requireExceptionCacheCondition($response->getStatusCode() === $status, 'response status');
    requireExceptionCacheCondition(is_string($body) && ! str_contains($body, 'cache-marker'), 'confidential response body');
    requireExceptionCacheCondition($response->headers->hasCacheControlDirective('private') && $response->headers->hasCacheControlDirective('no-store'), 'cache policy');
    requireExceptionCacheCondition($response->headers->get('X-Content-Type-Options') === 'nosniff' && $response->headers->get('X-Frame-Options') === 'DENY', 'security headers');
    requireExceptionCacheCondition($response->headers->get('Strict-Transport-Security') === 'max-age=300', 'HTTPS policy');
    requireExceptionCacheCondition(! $response->headers->has('X-Private-Debug'), 'confidential response headers');

    if ($method === 'HEAD') {
        requireExceptionCacheCondition($body === '', 'HEAD body');
    } elseif ($json) {
        requireExceptionCacheCondition($response->headers->get('Content-Type') === 'application/json', 'JSON representation');
        $payload = json_decode($body, true);
        requireExceptionCacheCondition(is_array($payload) && isset($payload['message']), 'JSON message');
        requireExceptionCacheCondition(array_keys($payload) === ($status === 422 ? ['message', 'errors'] : ['message']), 'JSON contract');

        if ($status === 422) {
            requireExceptionCacheCondition($payload['errors'] === ['email' => ['The email field is required.']], 'validation contract');
        }
    } else {
        requireExceptionCacheCondition(str_starts_with((string) $response->headers->get('Content-Type'), 'text/html'), 'HTML representation');
    }

    if ($status === 503) {
        requireExceptionCacheCondition($response->headers->get('Retry-After') === '60', 'retry header');
    }

    requireExceptionCacheCondition(config('app.debug') === $expectedDebug, 'debug lifecycle');
    $kernel->terminate($request, $response);
}

// Exercise the actual cached production bootstrap with isolated diagnostic sinks.
$diagnosticDirectory = sys_get_temp_dir().'/sms-cached-diagnostic-'.bin2hex(random_bytes(8));
requireExceptionCacheCondition(mkdir($diagnosticDirectory, 0700), 'isolated diagnostic directory');
$primaryDiagnostic = $diagnosticDirectory.'/primary.log';
$emergencyDiagnostic = $diagnosticDirectory.'/emergency.log';

register_shutdown_function(static function () use ($diagnosticDirectory, $primaryDiagnostic, $emergencyDiagnostic): void {
    foreach ([$primaryDiagnostic, $emergencyDiagnostic] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }

    rmdir($diagnosticDirectory);
});

config([
    'logging.default' => 'single',
    'logging.channels.single.path' => $primaryDiagnostic,
    'logging.channels.single.level' => 'debug',
    'logging.channels.emergency.path' => $emergencyDiagnostic,
]);
Log::forgetChannel('single');
Log::flushSharedContext();
Context::add('secret', 'synthetic-ambient-diagnostic-cache-marker');
Log::shareContext(['authorization' => 'synthetic-shared-diagnostic-cache-marker']);

report(new RuntimeException('synthetic-exception-diagnostic-cache-marker'));
Log::warning('Report export cleanup failed.', ['report_export_request_id' => 42, 'path' => 'synthetic-path-diagnostic-cache-marker']);

Log::channel('single')->getLogger()->pushProcessor(static fn (LogRecord $record): LogRecord => $record->with(
    message: 'synthetic-processed-diagnostic-cache-marker',
    extra: ['secret' => 'synthetic-extra-diagnostic-cache-marker'],
));
Log::error('synthetic-operational-diagnostic-cache-marker');

config(['logging.default' => 'synthetic-invalid-channel-diagnostic-cache-marker']);
Log::error('synthetic-fallback-diagnostic-cache-marker');

requireExceptionCacheCondition(is_file($primaryDiagnostic) && is_file($emergencyDiagnostic), 'diagnostic sinks');
$primary = file_get_contents($primaryDiagnostic);
$emergency = file_get_contents($emergencyDiagnostic);
requireExceptionCacheCondition(is_string($primary) && str_contains($primary, 'Production exception reported.') && str_contains($primary, '"report_export_request_id":42'), 'bounded primary diagnostics');
requireExceptionCacheCondition(is_string($emergency) && str_contains($emergency, 'Production operational diagnostic.'), 'confidential emergency diagnostics');
requireExceptionCacheCondition(! str_contains($primary.$emergency, 'diagnostic-cache-marker'), 'diagnostic confidentiality');
requireExceptionCacheCondition(! str_contains($primary.$emergency, '[stacktrace]'), 'diagnostic trace exclusion');
Context::flush();
Log::flushSharedContext();

echo "Cached production exception response verification passed.\n";
