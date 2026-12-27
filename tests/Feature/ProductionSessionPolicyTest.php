<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\ProductionSessionFixture;

beforeEach(function (): void {
    Request::setTrustedProxies([], 0);
    Request::setTrustedHosts([]);

    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.url' => 'https://school.example.test',
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.previous_keys' => [],
        'security.transport.trusted_proxies' => [],
        'security.transport.trusted_hosts' => [],
        'security.headers.hsts.enabled' => true,
        'security.headers.hsts.max_age' => 300,
        'security.headers.hsts.include_subdomains' => false,
        ...ProductionSessionFixture::configuration('sms-session-policy-test'),
    ]);

    ProductionSessionFixture::resetServices();

    Route::get('/__production-session-probe', function (Request $request) {
        $request->session()->put('policy_probe', 'private-session-payload-marker');

        return response()->json(['session_started' => $request->hasSession()]);
    })->middleware('web');
});

afterEach(function (): void {
    Request::setTrustedProxies([], 0);
    Request::setTrustedHosts([]);
});

it('rejects unsafe production session settings without exposing their values', function (string $key, string $label, mixed $value): void {
    config([$key => $value]);

    $status = Artisan::call('security:check-production', ['--require-production' => true]);
    $output = Artisan::output();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->and($output)->not->toContain('private-session-config-marker')
        ->and(config($key))->toBe($value);
})->with([
    'array driver cannot support database revocation' => ['session.driver', 'SESSION_DRIVER', 'array'],
    'file driver cannot support database revocation' => ['session.driver', 'SESSION_DRIVER', 'file'],
    'cookie driver cannot support database revocation' => ['session.driver', 'SESSION_DRIVER', 'cookie'],
    'redis driver cannot support database revocation' => ['session.driver', 'SESSION_DRIVER', 'redis'],
    'unsupported driver' => ['session.driver', 'SESSION_DRIVER', 'private-session-config-marker'],
    'null driver' => ['session.driver', 'SESSION_DRIVER', null],
    'unencrypted sessions' => ['session.encrypt', 'SESSION_ENCRYPT', false],
    'ambiguous encryption switch' => ['session.encrypt', 'SESSION_ENCRYPT', 'true'],
    'missing encryption switch' => ['session.encrypt', 'SESSION_ENCRYPT', null],
    'insecure session cookie' => ['session.secure', 'SESSION_SECURE_COOKIE', false],
    'implicit secure cookie' => ['session.secure', 'SESSION_SECURE_COOKIE', null],
    'ambiguous secure switch' => ['session.secure', 'SESSION_SECURE_COOKIE', 'true'],
    'numeric secure switch' => ['session.secure', 'SESSION_SECURE_COOKIE', 1],
    'script-readable session cookie' => ['session.http_only', 'SESSION_HTTP_ONLY', false],
    'ambiguous HttpOnly switch' => ['session.http_only', 'SESSION_HTTP_ONLY', 'true'],
    'missing HttpOnly switch' => ['session.http_only', 'SESSION_HTTP_ONLY', null],
    'cross-site session cookie' => ['session.same_site', 'SESSION_SAME_SITE', 'none'],
    'unspecified same-site policy' => ['session.same_site', 'SESSION_SAME_SITE', null],
    'malformed same-site policy' => ['session.same_site', 'SESSION_SAME_SITE', 'private-session-config-marker'],
    'array same-site policy' => ['session.same_site', 'SESSION_SAME_SITE', ['lax']],
    'parent domain cookie' => ['session.domain', 'SESSION_DOMAIN', '.example.test'],
    'explicit canonical domain cookie' => ['session.domain', 'SESSION_DOMAIN', 'school.example.test'],
    'empty domain value' => ['session.domain', 'SESSION_DOMAIN', ''],
    'malformed domain' => ['session.domain', 'SESSION_DOMAIN', 'private-session-config-marker/path'],
    'relative path' => ['session.path', 'SESSION_PATH', 'login'],
    'unrelated restricted path' => ['session.path', 'SESSION_PATH', '/login'],
    'malformed path' => ['session.path', 'SESSION_PATH', '/;private-session-config-marker'],
    'missing path' => ['session.path', 'SESSION_PATH', null],
    'blank cookie name' => ['session.cookie', 'SESSION_COOKIE', ''],
    'ambiguous cookie name' => ['session.cookie', 'SESSION_COOKIE', 'private-session-config-marker;cookie'],
    'csrf cookie name collision' => ['session.cookie', 'SESSION_COOKIE', 'XSRF-TOKEN'],
    'partitioned session' => ['session.partitioned', 'SESSION_PARTITIONED_COOKIE', true],
    'ambiguous partitioned flag' => ['session.partitioned', 'SESSION_PARTITIONED_COOKIE', 'false'],
    'missing partitioned flag' => ['session.partitioned', 'SESSION_PARTITIONED_COOKIE', null],
    'ambiguous browser-close flag' => ['session.expire_on_close', 'SESSION_EXPIRE_ON_CLOSE', 'false'],
    'missing browser-close flag' => ['session.expire_on_close', 'SESSION_EXPIRE_ON_CLOSE', null],
]);

it('rejects unsafe production idle session lifetimes without modifying the resolved configuration', function (mixed $lifetime): void {
    config(['session.lifetime' => $lifetime]);

    $status = Artisan::call('security:check-production', ['--require-production' => true]);

    expect($status)->toBe(1)
        ->and(Artisan::output())->toContain('SESSION_LIFETIME')
        ->not->toContain('private-session-config-marker')
        ->and(config('session.lifetime'))->toBe($lifetime);
})->with([
    'zero' => [0],
    'negative' => [-1],
    'beyond the production idle limit' => [121],
    'one day' => [1440],
    'numeric string beyond limit' => ['121'],
    'partial number' => ['120private-session-config-marker'],
    'decimal string' => ['60.5'],
    'float' => [60.5],
    'scientific notation' => ['1e2'],
    'boolean' => [true],
    'null' => [null],
    'array' => [[120]],
    'blank' => [''],
    'leading zeros' => ['0120'],
    'leading space' => [' 120'],
    'overflow' => ['99999999999999999999999999999999999'],
]);

it('does not let environment loading silently coerce invalid session lifetimes', function (string $lifetime): void {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo json_encode(require "config/session.php", JSON_THROW_ON_ERROR);'],
        base_path(),
        ['SESSION_LIFETIME' => $lifetime],
    );

    $process->mustRun();
    $resolved = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    config(['session.lifetime' => $resolved['lifetime']]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('SESSION_LIFETIME')
        ->not->toContain('private-session-env-marker');
})->with([
    'partially numeric' => ['120private-session-env-marker'],
    'nonnumeric' => ['private-session-env-marker'],
    'scientific notation' => ['1e2'],
    'fraction' => ['60.5'],
    'blank' => [''],
    'overflow' => ['99999999999999999999999999999999999'],
]);

it('reports multiple unsafe session settings using only stable setting labels', function (): void {
    config([
        'session.driver' => 'private-session-config-marker',
        'session.encrypt' => false,
        'session.secure' => false,
        'session.http_only' => false,
        'session.lifetime' => 121,
        'session.domain' => 'private-session-config-marker.example.test',
    ]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(1)
        ->and(Artisan::output())->toContain(
            'SESSION_DRIVER',
            'SESSION_ENCRYPT',
            'SESSION_SECURE_COOKIE',
            'SESSION_HTTP_ONLY',
            'SESSION_LIFETIME',
            'SESSION_DOMAIN',
        )
        ->not->toContain('private-session-config-marker');
});

it('accepts the database-backed production session profile and permitted explicit policy variants', function (array $overrides): void {
    config($overrides);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('passed');
})->with([
    'template defaults' => [[]],
    'minimum duration' => [['session.lifetime' => 1]],
    'canonical env duration' => [['session.lifetime' => '120']],
    'strict same-site and browser-close expiry' => [['session.same_site' => 'strict', 'session.expire_on_close' => true]],
    'deployment subpath' => [['app.url' => 'https://school.example.test/campus', 'session.path' => '/campus']],
    'host-prefixed session cookie' => [['session.cookie' => '__Host-sms-session']],
]);

it('rejects an incompatible host-prefixed cookie path', function (): void {
    config([
        'app.url' => 'https://school.example.test/campus',
        'session.path' => '/campus',
        'session.cookie' => '__Host-sms-session',
    ]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('SESSION_COOKIE');
});

it('fails closed before a production web session is started with an unsafe policy', function (string $key, mixed $value): void {
    config([$key => $value]);

    $response = $this->getJson('https://school.example.test/__production-session-probe')
        ->assertStatus(503)
        ->assertJsonMissingPath('session_started')
        ->assertDontSee('private-session-config-marker');

    expect($response->headers->getCookies())->toBe([])
        ->and(DB::table('sessions')->count())->toBe(0);
})->with([
    'non-revocable driver' => ['session.driver', 'array'],
    'unencrypted session storage' => ['session.encrypt', false],
    'insecure cookie' => ['session.secure', false],
    'script-readable cookie' => ['session.http_only', false],
    'cross-site cookie' => ['session.same_site', 'none'],
    'shared cookie domain' => ['session.domain', '.example.test'],
    'excessive idle lifetime' => ['session.lifetime', 121],
    'partitioned cookie' => ['session.partitioned', true],
]);

it('preserves stateless health checks even when web session configuration is invalid', function (): void {
    config(['session.secure' => false]);

    $response = $this->get('https://school.example.test/up')->assertOk();

    expect($response->headers->getCookies())->toBe([]);
});

it('issues secure host-only session cookies on recognized HTTPS with the expected expiry', function (): void {
    $this->travelTo(now()->startOfSecond());

    $response = $this->getJson('https://school.example.test/__production-session-probe')
        ->assertOk()
        ->assertJsonPath('session_started', true)
        ->assertHeader('Strict-Transport-Security', 'max-age=300');

    $cookie = $response->getCookie('sms-session-policy-test', false);

    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getDomain())->toBeNull()
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->getExpiresTime())->toBe(now()->timestamp + 120 * 60);
});

it('uses the configured strict same-site and browser-session expiry without disabling cookie security', function (): void {
    config([
        'session.same_site' => 'strict',
        'session.expire_on_close' => true,
    ]);

    ProductionSessionFixture::resetServices();

    $response = $this->getJson('https://school.example.test/__production-session-probe')->assertOk();
    $cookie = $response->getCookie('sms-session-policy-test', false);

    expect($cookie)->not->toBeNull()
        ->and($cookie->getSameSite())->toBe('strict')
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getExpiresTime())->toBe(0);
});

it('retains secure cookie flags without treating a spoofed HTTP request as HTTPS', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $response = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
        ->getJson('http://school.example.test/__production-session-probe', ['X-Forwarded-Proto' => 'https'])
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');

    $cookie = $response->getCookie('sms-session-policy-test', false);

    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue();
});

it('issues secure cookies when HTTPS is recognized through an approved proxy', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__production-session-probe', ['X-Forwarded-Proto' => 'https'])
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=300');

    $cookie = $response->getCookie('sms-session-policy-test', false);

    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getDomain())->toBeNull();
});

it('preserves secure session and remember cookies without making the CSRF cookie HttpOnly', function (): void {
    $user = User::factory()->create();

    $response = $this->actingAsGuest()
        ->post('https://school.example.test/login', [
            'email' => $user->email,
            'password' => 'password',
            'remember' => true,
        ])
        ->assertRedirect('https://school.example.test/dashboard');

    $this->assertAuthenticatedAs($user);

    foreach (['sms-session-policy-test', Auth::guard('web')->getRecallerName()] as $name) {
        $cookie = $response->getCookie($name, false);

        expect($cookie)->not->toBeNull()
            ->and($cookie->isSecure())->toBeTrue()
            ->and($cookie->isHttpOnly())->toBeTrue()
            ->and($cookie->getSameSite())->toBe('lax')
            ->and($cookie->getDomain())->toBeNull();
    }

    $csrf = $response->getCookie('XSRF-TOKEN', false);

    expect($csrf)->not->toBeNull()
        ->and($csrf->isSecure())->toBeTrue()
        ->and($csrf->isHttpOnly())->toBeFalse()
        ->and($csrf->getSameSite())->toBe('lax')
        ->and($csrf->getDomain())->toBeNull();
});

it('encrypts database session payloads while preserving legitimate persisted data', function (): void {
    $this->getJson('https://school.example.test/__production-session-probe')->assertOk();

    $payload = DB::table('sessions')->where('id', app('session.store')->getId())->value('payload');

    expect($payload)->toBeString();

    $decoded = base64_decode($payload, true);

    expect($decoded)->toBeString()
        ->not->toContain('private-session-payload-marker')
        ->and(app('encrypter')->decrypt($decoded))->toContain('private-session-payload-marker');
});

it('preserves active database sessions and rejects idle sessions beyond the configured lifetime', function (int $age, bool $active): void {
    $this->travelTo(now()->startOfSecond());

    $id = Str::random(40);
    $marker = 'private-session-idle-marker';

    DB::table('sessions')->insert([
        'id' => $id,
        'payload' => base64_encode($marker),
        'last_activity' => now()->timestamp - $age,
    ]);

    $handler = app('session.store')->getHandler();

    expect($handler)->toBeInstanceOf(DatabaseSessionHandler::class)
        ->and($handler->read($id))->toBe($active ? $marker : '');
})->with([
    'one second within the lifetime' => [7199, true],
    'one second beyond the lifetime' => [7201, false],
]);

it('preserves local HTTP session compatibility without production policy enforcement', function (): void {
    config([
        'app.env' => 'local',
        'app.url' => 'http://localhost:8000',
        'session.driver' => 'array',
        'session.encrypt' => false,
        'session.secure' => false,
    ]);

    ProductionSessionFixture::resetServices();

    expect(Artisan::call('security:check-production'))->toBe(0);

    $response = $this->getJson('http://localhost:8000/__production-session-probe')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');

    $cookie = $response->getCookie('sms-session-policy-test', false);

    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeFalse()
        ->and($cookie->isHttpOnly())->toBeTrue();
});

it('rejects additional ambiguous cookie settings using confidential diagnostics', function (array $overrides, string $label): void {
    config($overrides);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(1)
        ->and(Artisan::output())->toContain($label)
        ->not->toContain('private-session-edge-marker');
})->with([
    'array cookie name' => [['session.cookie' => ['private-session-edge-marker']], 'SESSION_COOKIE'],
    'control character in cookie name' => [['session.cookie' => "private-session-edge-marker\n"], 'SESSION_COOKIE'],
    'CSRF namespace collision' => [['session.cookie' => 'xsrf-token'], 'SESSION_COOKIE'],
    'remember cookie namespace collision' => [['session.cookie' => 'remember_web_private-session-edge-marker'], 'SESSION_COOKIE'],
    'URL-encoded path delimiter' => [['app.url' => 'https://school.example.test/campus%2Fprivate-session-edge-marker', 'session.path' => '/campus%2Fprivate-session-edge-marker'], 'SESSION_PATH'],
    'dot path segment' => [['app.url' => 'https://school.example.test/campus/../private-session-edge-marker', 'session.path' => '/campus/../private-session-edge-marker'], 'SESSION_PATH'],
    'empty path segment' => [['app.url' => 'https://school.example.test/campus//private-session-edge-marker', 'session.path' => '/campus//private-session-edge-marker'], 'SESSION_PATH'],
    'trailing slash excludes exact base URL' => [['app.url' => 'https://school.example.test/campus/', 'session.path' => '/campus/'], 'SESSION_PATH'],
    'case-insensitive host prefix cannot use scoped path' => [['app.url' => 'https://school.example.test/campus', 'session.path' => '/campus', 'session.cookie' => '__host-private-session-edge-marker'], 'SESSION_COOKIE'],
    'combined host and HTTP prefix cannot use scoped path' => [['app.url' => 'https://school.example.test/campus', 'session.path' => '/campus', 'session.cookie' => '__Host-Http-private-session-edge-marker'], 'SESSION_COOKIE'],
]);

it('accepts compatible scoped paths and cookie prefixes', function (array $overrides): void {
    config($overrides);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(0);
})->with([
    'base URL trailing slash normalized to exact base path' => [['app.url' => 'https://school.example.test/campus/', 'session.path' => '/campus']],
    'nested deployment scope' => [['app.url' => 'https://school.example.test/campus/office', 'session.path' => '/campus/office']],
    'secure prefix on scoped path' => [['app.url' => 'https://school.example.test/campus', 'session.path' => '/campus', 'session.cookie' => '__Secure-sms']],
    'host and HTTP prefix on root path' => [['session.cookie' => '__Host-Http-sms']],
    'HTTP prefix' => [['session.cookie' => '__Http-sms']],
]);

it('rejects noncanonical lifetime representations without coercion', function (mixed $lifetime): void {
    config(['session.lifetime' => $lifetime]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('SESSION_LIFETIME')
        ->and(config('session.lifetime'))->toBe($lifetime);
})->with([
    'trailing space' => ['120 '],
    'newline' => ["120\n"],
    'explicit plus' => ['+1'],
    'non-ASCII digits' => ['١٢٠'],
    'float whole number' => [120.0],
    'zero string' => ['0'],
    'negative string' => ['-1'],
]);

it('rejects malformed policy on real guest and protected web routes without starting a session', function (string $key, mixed $value): void {
    config([$key => $value]);

    $this->actingAsGuest();

    $html = $this->get('https://school.example.test/login')
        ->assertStatus(503)
        ->assertSeeText('Service Unavailable.')
        ->assertDontSee('private-session-edge-marker');

    $json = $this->getJson('https://school.example.test/dashboard')
        ->assertStatus(503)
        ->assertExactJson(['message' => 'Service Unavailable.']);

    $post = $this->postJson('https://school.example.test/login', [
        'email' => 'private-session-edge-marker@example.test',
        'password' => 'private-session-edge-marker',
    ])->assertStatus(503)
        ->assertExactJson(['message' => 'Service Unavailable.']);

    foreach ([$html, $json, $post] as $response) {
        expect($response->headers->getCookies())->toBe([])
            ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    }

    expect(DB::table('sessions')->count())->toBe(0);
})->with([
    'unsupported storage driver' => ['session.driver', 'private-session-edge-marker'],
    'invalid lifetime string' => ['session.lifetime', 'private-session-edge-marker'],
    'array lifetime' => ['session.lifetime', [120]],
    'malformed cookie name' => ['session.cookie', ['private-session-edge-marker']],
    'malformed path' => ['session.path', ['private-session-edge-marker']],
    'malformed same-site' => ['session.same_site', ['private-session-edge-marker']],
    'invalid browser-close flag' => ['session.expire_on_close', 'private-session-edge-marker'],
]);

it('keeps public stateless API credential validation independent of an invalid web policy', function (): void {
    config(['session.lifetime' => 'private-session-edge-marker']);

    $response = $this->postJson('https://school.example.test/api/v1/auth/token', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password']);

    expect($response->headers->getCookies())->toBe([])
        ->and(DB::table('sessions')->count())->toBe(0);
});

it('uses canonical string lifetimes for actual secure cookies and database idle expiration', function (string $lifetime): void {
    config(['session.lifetime' => $lifetime]);
    ProductionSessionFixture::resetServices();

    $this->travelTo(now()->startOfSecond());

    $response = $this->getJson('https://school.example.test/__production-session-probe')->assertOk();
    $cookie = $response->getCookie('sms-session-policy-test', false);

    expect($cookie)->not->toBeNull()
        ->and($cookie->getExpiresTime())->toBe(now()->timestamp + (int) $lifetime * 60)
        ->and($cookie->isSecure())->toBeTrue();

    $handler = app('session.store')->getHandler();

    foreach ([-1, 1] as $offset) {
        $id = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $id,
            'payload' => base64_encode('idle-boundary-marker'),
            'last_activity' => now()->timestamp - ((int) $lifetime * 60 + $offset),
        ]);

        expect($handler->read($id))->toBe($offset === -1 ? 'idle-boundary-marker' : '');
    }
})->with(['1', '120']);
