<?php

use App\Services\ProductionConfigurationValidator;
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
        'session.driver' => 'database',
        'session.connection' => null,
        'session.table' => 'sessions',
        'session.encrypt' => true,
        'session.lifetime' => 120,
        'session.expire_on_close' => false,
        'session.cookie' => 'sms-production-test-session',
        'session.path' => '/',
        'session.domain' => null,
        'session.secure' => true,
        'session.http_only' => true,
        'session.same_site' => 'lax',
        'session.partitioned' => false,
        'session.lottery' => [0, 100],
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

it('accepts supported encryption ciphers and compatible rotated keys', function (string $cipher, int $length): void {
    config([
        'app.cipher' => $cipher,
        'app.key' => 'base64:'.base64_encode(str_repeat('k', $length)),
        'app.previous_keys' => [
            1 => str_repeat('p', $length),
            3 => 'base64:'.base64_encode(str_repeat('q', $length)),
        ],
    ]);

    [$status, $output] = runProductionConfigurationCheck(['--require-production' => true]);

    expect($status)->toBe(0)
        ->and(strtolower($output))->toContain('passed')
        ->and($output)->not->toContain(config('app.key'))
        ->and($output)->not->toContain(config('app.previous_keys.1'))
        ->and($output)->not->toContain(config('app.previous_keys.3'));
})->with([
    'AES-128-CBC' => ['AES-128-CBC', 16],
    'AES-128-GCM' => ['AES-128-GCM', 16],
    'AES-256-GCM' => ['AES-256-GCM', 32],
    'lowercase AES-256-CBC' => ['aes-256-cbc', 32],
]);

it('rejects blank decoded keys and noncanonical or incompatible base64 encodings', function (string $key): void {
    config(['app.key' => $key]);

    [$status, $output] = runProductionConfigurationCheck(['--require-production' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_KEY')
        ->and($output)->not->toContain($key);
})->with([
    'encoded whitespace' => ['base64:'.base64_encode(str_repeat(' ', 32))],
    'encoded null bytes' => ['base64:'.base64_encode(str_repeat("\0", 32))],
    'missing padding' => ['base64:'.rtrim(base64_encode(str_repeat('k', 32)), '=')],
    'embedded line break' => ['base64:'.substr_replace(base64_encode(str_repeat('k', 32)), "\n", 12, 0)],
    'excess padding' => ['base64:'.base64_encode(str_repeat('k', 32)).'='],
    'incompatible key length' => ['base64:'.base64_encode(str_repeat('k', 16))],
]);

it('rejects malformed previous-key configuration without exposing its values', function (mixed $previousKeys): void {
    config(['app.previous_keys' => $previousKeys]);

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_PREVIOUS_KEYS')
        ->and($output)->not->toContain('private-rotation-marker');
})->with([
    'null configuration' => [null],
    'scalar configuration' => ['private-rotation-marker'],
    'boolean configuration' => [true],
    'nested key' => [[['private-rotation-marker']]],
    'incompatible key size' => [['base64:'.base64_encode('private-rotation-marker')]],
    'blank decoded key' => [['base64:'.base64_encode(str_repeat(' ', 32))]],
]);

it('rejects malformed cipher configuration without throwing or leaking values', function (mixed $cipher): void {
    config(['app.cipher' => $cipher]);

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_CIPHER')
        ->and($output)->not->toContain('private-cipher-marker');
})->with([
    'null cipher' => [null],
    'array cipher' => [['private-cipher-marker']],
    'boolean cipher' => [false],
]);

it('accepts clean HTTPS deployment URLs with a subdirectory, port or trailing slash', function (string $url): void {
    config(['app.url' => $url]);

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(0)
        ->and(strtolower($output))->toContain('passed')
        ->and($output)->not->toContain($url);
})->with([
    'subdirectory' => ['https://student-management.example.test/sms'],
    'custom HTTPS port' => ['https://student-management.example.test:8443/sms/'],
    'trailing slash' => ['https://student-management.example.test/'],
]);

it('rejects ambiguous or control-character production URLs without rendering their values', function (string $url): void {
    config(['app.url' => $url]);

    [$status, $output] = runProductionConfigurationCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_URL')
        ->and($output)->not->toContain('private-url-marker');
})->with([
    'backslash' => ['https://student-management.example.test\private-url-marker'],
    'embedded tab' => ["https://student-management.example.test/private-url-marker\tpath"],
    'embedded newline' => ["https://student-management.example.test/private-url-marker\npath"],
    'embedded null byte' => ["https://student-management.example.test/private-url-marker\0path"],
    'empty query' => ['https://student-management.example.test/private-url-marker?'],
    'empty fragment' => ['https://student-management.example.test/private-url-marker#'],
    'empty user information' => ['https://@student-management.example.test/private-url-marker'],
    'malformed port' => ['https://student-management.example.test:99999/private-url-marker'],
]);

it('fails explicit deployment verification for malformed environment types', function (mixed $environment): void {
    config(['app.env' => $environment]);

    [$status, $output] = runProductionConfigurationCheck(['--require-production' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain('APP_ENV')
        ->and($output)->not->toContain('private-environment-marker');
})->with([
    'missing environment' => [null],
    'array environment' => [['private-environment-marker']],
    'boolean environment' => [true],
]);

it('returns stable reusable violation labels without changing configuration', function (): void {
    config([
        'app.debug' => true,
        'app.key' => 'private-key-marker',
        'app.previous_keys' => ['private-previous-key-marker'],
        'app.url' => 'https://private-url-marker@student-management.example.test',
    ]);

    $before = config('app');
    $validator = app(ProductionConfigurationValidator::class);
    $violations = $validator->violations();

    expect(array_keys($violations))->toBe(['APP_DEBUG', 'APP_KEY', 'APP_PREVIOUS_KEYS', 'APP_URL'])
        ->and(implode(' ', $violations))->not->toContain('private-key-marker')
        ->not->toContain('private-previous-key-marker')
        ->not->toContain('private-url-marker')
        ->and(config('app'))->toBe($before);
});
