<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/guard.php';

$nonce = getenv('BROWSER_FIXTURE_NONCE');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || ! is_string($nonce) || (! hash_equals($nonce, $_SERVER['HTTP_X_BROWSER_FIXTURE'] ?? '')
        && ! hash_equals($nonce, $_COOKIE['sms_browser_boundary'] ?? ''))) {
    http_response_code(404);

    return;
}

$app = browserFixtureApplication();
header('X-Browser-Fixture: '.$nonce);

if ($path === '/__browser_fixture') {
    http_response_code(204);

    return;
}

if ($path === '/__browser_fixture_export_probe') {
    $app->make(Kernel::class)->bootstrap();
    require __DIR__.'/probe.php';
    header('Content-Type: application/json');
    echo json_encode(browserExportProbe(), JSON_THROW_ON_ERROR);

    return;
}

// Permit only actual built assets inside public/build; never expose storage.
$build = realpath(__DIR__.'/../../../public/build');
$file = is_string($path) && str_starts_with($path, '/build/')
    ? realpath(__DIR__.'/../../../public'.$path)
    : false;

if (is_string($build) && is_string($file) && str_starts_with($file, $build.DIRECTORY_SEPARATOR) && is_file($file)) {
    return false;
}

$app->handleRequest(Request::capture());
