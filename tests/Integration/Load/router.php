<?php

use Illuminate\Http\Request;

require __DIR__.'/guard.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$nonce = getenv('LOAD_FIXTURE_NONCE');
$method = $_SERVER['REQUEST_METHOD'] ?? '';

if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || ! is_string($nonce) || ! hash_equals($nonce, $_SERVER['HTTP_X_LOAD_FIXTURE'] ?? '')
    || ($method !== 'GET' && ! ($method === 'POST' && $path === '/login'))
    || ! in_array($path, ['/__load_fixture', '/up', '/login', '/dashboard', '/reports/attendance', '/reports/examinations', '/api/v1/auth/me', '/api/v1/students', '/api/v1/teachers', '/api/v1/academic-classes', '/api/v1/subjects'], true)) {
    http_response_code(404);

    return;
}

$app = loadFixtureApplication();
header('X-Load-Fixture: '.$nonce);

if ($path === '/__load_fixture') {
    http_response_code(204);

    return;
}

$app->handleRequest(Request::capture());
