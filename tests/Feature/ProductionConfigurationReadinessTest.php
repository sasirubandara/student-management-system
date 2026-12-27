<?php

use Dotenv\Dotenv;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.cipher' => 'AES-256-CBC',
        'app.previous_keys' => [],
        'app.url' => 'https://student-management.example.test',
    ]);
});

function runProductionConfigurationCheck(array $options = []): array
{
    $status = Artisan::call('security:check-production', $options);

    return [$status, Artisan::output()];
}

it('passes a correctly configured production environment without exposing encryption keys', function (string $key): void {
    config([
        'app.key' => $key,
        'app.previous_keys' => ['base64:'.base64_encode(str_repeat('p', 32))],
    ]);

    [$status, $output] = runProductionConfigurationCheck(['--require-production' => true]);

    expect($status)->toBe(0)
        ->and(strtolower($output))->toContain('passed')
        ->and($output)->not->toContain($key)
        ->and($output)->not->toContain(config('app.previous_keys.0'));
})->with([
    'base64 key' => ['base64:'.base64_encode(str_repeat('k', 32))],
    'raw key' => [str_repeat('k', 32)],
]);

it('skips production checks during local development and testing without changing configuration', function (string $environment): void {
    config([
        'app.env' => $environment,
        'app.debug' => true,
        'app.key' => null,
        'app.url' => 'http://localhost:8000',
    ]);

    $before = config('app');

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(0)
        ->and(strtolower($output))->toContain('skipped')
        ->and(config('app'))->toBe($before);
})->with(['local', 'testing']);

it('fails a deployment preflight when the environment is not production', function (string $environment): void {
    config(['app.env' => $environment]);

    [$status, $output] = runProductionConfigurationCheck(['--require-production' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_ENV')
        ->and($output)->not->toContain('private-environment-marker');
})->with(['local', 'testing', 'staging', 'private-environment-marker']);

it('rejects enabled or malformed production debug settings', function (mixed $debug): void {
    config(['app.debug' => $debug]);

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_DEBUG');
})->with([
    'enabled' => [true],
    'unexpected string' => ['true'],
    'missing value' => [null],
]);

it('rejects missing, malformed or unsupported production application keys', function (mixed $key): void {
    config(['app.key' => $key]);

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_KEY');

    if (is_string($key) && trim($key) !== '') {
        expect($output)->not->toContain($key);
    }
})->with([
    'missing' => [null],
    'empty' => [''],
    'whitespace' => [str_repeat(' ', 32)],
    'short raw key' => ['private-short-key-marker'],
    'short encoded key' => ['base64:'.base64_encode('private-short-marker')],
    'invalid base64' => ['base64:private-invalid!'],
    'invalid value type' => [['private-array-key-marker']],
]);

it('rejects an unsupported application cipher without disclosing its supplied value', function (): void {
    config(['app.cipher' => 'private-invalid-cipher-marker']);

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_CIPHER')
        ->and($output)->not->toContain('private-invalid-cipher-marker');
});

it('rejects invalid previous encryption keys without disclosing the rotation material', function (): void {
    config(['app.previous_keys' => [
        'base64:'.base64_encode(str_repeat('p', 32)),
        'private-invalid-previous-key-marker',
    ]]);

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_PREVIOUS_KEYS')
        ->and($output)->not->toContain('private-invalid-previous-key-marker')
        ->and($output)->not->toContain(config('app.previous_keys.0'));
});

it('requires an absolute clean HTTPS production application URL', function (mixed $url): void {
    config(['app.url' => $url]);

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_URL')
        ->and($output)->not->toContain('private-url-marker');
})->with([
    'missing' => [null],
    'empty' => [''],
    'HTTP endpoint' => ['http://student-management.example.test'],
    'relative URL' => ['/private-url-marker'],
    'missing host' => ['https:///private-url-marker'],
    'credentials' => ['https://private-url-marker:password@student-management.example.test'],
    'query string' => ['https://student-management.example.test?key=private-url-marker'],
    'fragment' => ['https://student-management.example.test#private-url-marker'],
    'whitespace' => [' https://student-management.example.test '],
    'invalid type' => [['private-url-marker']],
]);

it('reports every invalid production setting using stable labels without leaking secrets or mutating configuration', function (): void {
    config([
        'app.debug' => true,
        'app.key' => 'private-application-key-marker',
        'app.previous_keys' => ['private-previous-key-marker'],
        'app.url' => 'https://private-url-user:private-url-password@student-management.example.test',
        'database.connections.mysql.password' => 'private-database-password-marker',
        'database.connections.mysql.url' => 'mysql://user:private-database-url-marker@localhost/database',
        'database.redis.default.password' => 'private-cache-password-marker',
        'mail.mailers.smtp.password' => 'private-mail-password-marker',
    ]);

    $before = config()->all();

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_DEBUG')
        ->and($output)->toContain('APP_KEY')
        ->and($output)->toContain('APP_PREVIOUS_KEYS')
        ->and($output)->toContain('APP_URL')
        ->and(config()->all())->toBe($before);

    foreach ([
        'private-application-key-marker',
        'private-previous-key-marker',
        'private-url-user',
        'private-url-password',
        'private-database-password-marker',
        'private-database-url-marker',
        'private-cache-password-marker',
        'private-mail-password-marker',
    ] as $secret) {
        expect($output)->not->toContain($secret);
    }
});

it('provides an environment template compatible with local HTTP development', function (): void {
    $template = Dotenv::parse(file_get_contents(base_path('.env.example')));

    expect($template['APP_ENV'])->toBe('local')
        ->and($template['APP_KEY'])->toBe('')
        ->and($template['APP_URL'])->toStartWith('http://localhost')
        ->and($template['DB_CONNECTION'])->toBe('sqlite')
        ->and($template['SESSION_SECURE_COOKIE'])->toBe('false')
        ->and($template['SECURITY_HSTS_ENABLED'])->toBe('false')
        ->and($template['CACHE_STORE'])->toBe('database');
});

it('provides a separate production template with safe defaults and unpopulated secrets', function (): void {
    $path = base_path('.env.production.example');

    expect(is_file($path))->toBeTrue();

    $template = Dotenv::parse(file_get_contents($path));

    expect($template['APP_ENV'])->toBe('production')
        ->and($template['APP_DEBUG'])->toBe('false')
        ->and($template['APP_KEY'])->toBe('')
        ->and($template['APP_URL'])->toBe('')
        ->and($template['SESSION_SECURE_COOKIE'])->toBe('true')
        ->and($template['SESSION_HTTP_ONLY'])->toBe('true')
        ->and($template['SESSION_ENCRYPT'])->toBe('true')
        ->and($template['SECURITY_HSTS_ENABLED'])->toBe('false');
});
