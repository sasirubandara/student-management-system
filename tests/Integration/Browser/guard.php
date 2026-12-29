<?php

use Illuminate\Foundation\Application;

function browserFixtureApplication(): Application
{
    $root = getenv('BROWSER_FIXTURE_ROOT');
    $nonce = getenv('BROWSER_FIXTURE_NONCE');

    if (! is_string($root) || ! is_string($nonce) || ! preg_match('/^[a-f0-9]{64}$/D', $nonce)
        || realpath($root) !== $root || ! str_starts_with(basename($root), 'sms-browser-')
        || ! is_dir($root) || (fileperms($root) & 0077) !== 0
        || is_link($root.'/fixture.marker') || @file_get_contents($root.'/fixture.marker') !== $nonce
        || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
        || getenv('DB_DATABASE') !== $root.'/fixture.sqlite' || ! is_file($root.'/fixture.sqlite')
        || is_link($root.'/fixture.sqlite') || getenv('APP_CONFIG_CACHE') !== $root.'/config.php'
        || getenv('LARAVEL_STORAGE_PATH') !== $root.'/storage') {
        throw new RuntimeException('Invalid disposable browser fixture.');
    }

    require_once __DIR__.'/../../../vendor/autoload.php';

    $app = require __DIR__.'/../../../bootstrap/app.php';
    $app->useEnvironmentPath($root);
    $app->useStoragePath($root.'/storage');

    return $app;
}
