<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Process\Process;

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

    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    Facade::clearResolvedInstance('session.store');
    app()->forgetInstance('cookie');
    Facade::clearResolvedInstance('cookie');
    Auth::forgetGuards();
    app('redirect')->setSession(app('session.store'));

    Route::get('/__https-policy-target', fn () => response()->json(['reached' => true]))
        ->name('https-policy.target');

    Route::get('/__https-policy-signed', fn () => response()->json(['signed' => true]))
        ->middleware('signed')
        ->name('https-policy.signed');

    Route::get('/__https-policy-links', function (Request $request) {
        return response()->json([
            'secure' => $request->isSecure(),
            'url' => url('/__https-policy-target'),
            'route' => route('https-policy.target'),
            'asset' => asset('build/transport-probe.css'),
            'signed' => URL::signedRoute('https-policy.signed'),
        ]);
    });

    // These test-only route names are registered after the application boots.
    Route::getRoutes()->refreshNameLookups();
    URL::setRoutes(Route::getRoutes());
});

afterEach(function (): void {
    Request::setTrustedProxies([], 0);
    Request::setTrustedHosts([]);
});

dataset('invalid-hsts-switches', [
    'enabled string' => ['security.headers.hsts.enabled', 'SECURITY_HSTS_ENABLED', 'private-hsts-flag-marker'],
    'enabled false string' => ['security.headers.hsts.enabled', 'SECURITY_HSTS_ENABLED', 'false'],
    'enabled integer' => ['security.headers.hsts.enabled', 'SECURITY_HSTS_ENABLED', 1],
    'enabled null' => ['security.headers.hsts.enabled', 'SECURITY_HSTS_ENABLED', null],
    'enabled array' => ['security.headers.hsts.enabled', 'SECURITY_HSTS_ENABLED', [true]],
    'subdomains string' => ['security.headers.hsts.include_subdomains', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS', 'private-hsts-flag-marker'],
    'subdomains false string' => ['security.headers.hsts.include_subdomains', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS', 'false'],
    'subdomains integer' => ['security.headers.hsts.include_subdomains', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS', 1],
    'subdomains null' => ['security.headers.hsts.include_subdomains', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS', null],
    'subdomains array' => ['security.headers.hsts.include_subdomains', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS', [true]],
]);

dataset('invalid-hsts-ages', [
    'negative integer' => [-1],
    'negative string' => ['-300'],
    'decimal string' => ['300.5'],
    'float' => [300.5],
    'scientific notation' => ['3e2'],
    'nonnumeric suffix' => ['300private-hsts-age-marker'],
    'nonnumeric value' => ['private-hsts-age-marker'],
    'blank' => [''],
    'boolean true' => [true],
    'boolean false' => [false],
    'null' => [null],
    'array' => [[300]],
    'integer overflow' => ['9999999999999999999999999999999999999'],
]);

it('rejects non-boolean HSTS policy switches without exposing values', function (string $setting, string $label, mixed $value): void {
    config([$setting => $value]);

    $status = Artisan::call('security:check-production', ['--require-production' => true]);
    $output = Artisan::output();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->and($output)->not->toContain('private-hsts-flag-marker');
})->with('invalid-hsts-switches');

it('rejects malformed HSTS ages rather than coercing them to a valid or clearing policy', function (mixed $age): void {
    config(['security.headers.hsts.max_age' => $age]);

    $status = Artisan::call('security:check-production', ['--require-production' => true]);
    $output = Artisan::output();

    expect($status)->toBe(1)
        ->and($output)->toContain('SECURITY_HSTS_MAX_AGE')
        ->and($output)->not->toContain('private-hsts-age-marker');
})->with('invalid-hsts-ages');

it('suppresses HSTS on HTTPS when any policy switch is malformed', function (string $setting, string $label, mixed $value): void {
    config([$setting => $value]);

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
})->with('invalid-hsts-switches');

it('never advertises an HSTS policy when its maximum age is malformed', function (mixed $age): void {
    config(['security.headers.hsts.max_age' => $age]);

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
})->with('invalid-hsts-ages');

it('reports all invalid HSTS settings even when the policy is disabled or incomplete', function (): void {
    config([
        'security.headers.hsts.enabled' => false,
        'security.headers.hsts.max_age' => 'private-hsts-age-marker',
        'security.headers.hsts.include_subdomains' => 'private-hsts-flag-marker',
    ]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('SECURITY_HSTS_MAX_AGE', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS')
        ->not->toContain('private-hsts-age-marker', 'private-hsts-flag-marker');

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('does not let environment loading disguise malformed HSTS ages as valid integers', function (string $value): void {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; echo json_encode(require "config/security.php", JSON_THROW_ON_ERROR);'],
        base_path(),
        ['SECURITY_HSTS_MAX_AGE' => $value],
    );

    $process->mustRun();
    $resolved = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    config(['security.headers.hsts.max_age' => $resolved['headers']['hsts']['max_age']]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('SECURITY_HSTS_MAX_AGE')
        ->not->toContain('private-hsts-env-marker');

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'unparseable' => ['private-hsts-env-marker'],
    'partial number' => ['300private-hsts-env-marker'],
    'decimal' => ['1.5'],
    'negative' => ['-1'],
    'empty' => [''],
    'overflow' => ['9999999999999999999999999999999999999'],
]);

it('accepts explicit safe HSTS values including deliberate policy clearing', function (mixed $age, bool $subdomains, string $header): void {
    config([
        'security.headers.hsts.max_age' => $age,
        'security.headers.hsts.include_subdomains' => $subdomains,
    ]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('passed');

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', $header);
})->with([
    'custom integer' => [300, false, 'max-age=300'],
    'decimal environment string' => ['300', false, 'max-age=300'],
    'year with subdomains' => [31536000, true, 'max-age=31536000; includeSubDomains'],
    'explicit integer clearing' => [0, false, 'max-age=0'],
    'explicit string clearing' => ['0', false, 'max-age=0'],
]);

it('accepts a fully valid opt-out HSTS configuration without requiring deployment activation', function (): void {
    config(['security.headers.hsts.enabled' => false]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(0);

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('generates secure production links and assets without treating an untrusted HTTP request as secure', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
        ->getJson('http://school.example.test/__https-policy-links', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'private-forwarded.example.test',
            'X-Forwarded-Port' => '8444',
            'X-Forwarded-Prefix' => '/private-prefix',
        ])
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('url', 'https://school.example.test/__https-policy-target')
        ->assertJsonPath('route', 'https://school.example.test/__https-policy-target')
        ->assertJsonPath('asset', 'https://school.example.test/build/transport-probe.css')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('uses the verified canonical HTTPS origin instead of an insecure alias authority for generated links', function (): void {
    config([
        'app.url' => 'https://school.example.test:8443',
        'security.transport.trusted_hosts' => ['portal.example.test'],
    ]);

    $this->getJson('http://portal.example.test:8080/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('url', 'https://school.example.test:8443/__https-policy-target')
        ->assertJsonPath('route', 'https://school.example.test:8443/__https-policy-target')
        ->assertJsonPath('asset', 'https://school.example.test:8443/build/transport-probe.css')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('does not generate downgrade URLs on a TLS backend when the trusted proxy reports client HTTP', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('https://school.example.test/__https-policy-links', ['X-Forwarded-Proto' => 'http'])
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('route', 'https://school.example.test/__https-policy-target')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('preserves an approved HTTPS alias and explicit port in secure generated links', function (): void {
    config(['security.transport.trusted_hosts' => ['portal.example.test']]);

    $this->getJson('https://portal.example.test:8443/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('secure', true)
        ->assertJsonPath('url', 'https://portal.example.test:8443/__https-policy-target')
        ->assertJsonPath('route', 'https://portal.example.test:8443/__https-policy-target')
        ->assertJsonPath('asset', 'https://portal.example.test:8443/build/transport-probe.css')
        ->assertHeader('Strict-Transport-Security', 'max-age=300');
});

it('preserves the approved alias for HTTPS links behind a trusted proxy while ignoring other forwarded metadata', function (): void {
    config([
        'security.transport.trusted_proxies' => ['203.0.113.10'],
        'security.transport.trusted_hosts' => ['portal.example.test'],
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://portal.example.test/__https-policy-links', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'private-forwarded.example.test',
            'X-Forwarded-Port' => '8444',
            'X-Forwarded-Prefix' => '/private-prefix',
        ])
        ->assertOk()
        ->assertJsonPath('secure', true)
        ->assertJsonPath('url', 'https://portal.example.test/__https-policy-target')
        ->assertJsonPath('route', 'https://portal.example.test/__https-policy-target')
        ->assertJsonPath('asset', 'https://portal.example.test/build/transport-probe.css')
        ->assertHeader('Strict-Transport-Security', 'max-age=300');
});

it('generates a secure login redirect from a production HTTP request without falsely issuing HSTS', function (): void {
    $this->actingAsGuest()
        ->get('http://school.example.test/dashboard')
        ->assertRedirect('https://school.example.test/login')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('generates HTTPS signed URLs from HTTP and preserves signature validity only on the generated secure URL', function (): void {
    $response = $this->getJson('http://school.example.test/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertHeaderMissing('Strict-Transport-Security');

    $signed = $response->json('signed');

    expect($signed)->toStartWith('https://school.example.test/__https-policy-signed?');

    $this->getJson($signed)
        ->assertOk()
        ->assertExactJson(['signed' => true]);

    $this->getJson('http://'.substr($signed, strlen('https://')))
        ->assertForbidden()
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('preserves signed URL verification through a recognized HTTPS proxy', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__https-policy-links', ['X-Forwarded-Proto' => 'https'])
        ->assertOk();

    $signed = $response->json('signed');

    expect($signed)->toStartWith('https://school.example.test/__https-policy-signed?');

    $this->getJson('http://'.substr($signed, strlen('https://')), ['X-Forwarded-Proto' => 'https'])
        ->assertOk()
        ->assertExactJson(['signed' => true]);
});

it('does not retain production HTTPS link overrides when the environment changes to local or testing', function (string $environment): void {
    $this->getJson('http://school.example.test/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('route', 'https://school.example.test/__https-policy-target');

    config([
        'app.env' => $environment,
        'app.url' => 'http://localhost:8000',
    ]);

    $this->getJson('http://localhost:8000/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('url', 'http://localhost:8000/__https-policy-target')
        ->assertJsonPath('route', 'http://localhost:8000/__https-policy-target')
        ->assertJsonPath('asset', 'http://localhost:8000/build/transport-probe.css')
        ->assertHeaderMissing('Strict-Transport-Security');
})->with(['local', 'testing']);

it('preserves ordinary local HTTP link generation', function (): void {
    config([
        'app.env' => 'local',
        'app.url' => 'http://localhost:8000',
    ]);

    $this->getJson('http://localhost:8000/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('route', 'http://localhost:8000/__https-policy-target')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('generates secure production URLs independently of the HSTS opt-in setting', function (): void {
    config(['security.headers.hsts.enabled' => false]);

    $this->getJson('http://school.example.test/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('route', 'https://school.example.test/__https-policy-target')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('upgrades the stored intent from a real insecure guest request after successful authentication', function (): void {
    $user = User::factory()->create();

    $this->actingAsGuest()
        ->get('http://school.example.test/students?search=student')
        ->assertRedirect('https://school.example.test/login')
        ->assertHeaderMissing('Strict-Transport-Security');

    $this->post('https://school.example.test/login', [
        'email' => $user->email,
        'password' => 'password',
    ])
        ->assertRedirect('https://school.example.test/students?search=student')
        ->assertSessionMissing('url.intended')
        ->assertHeader('Strict-Transport-Security', 'max-age=300');

    $this->assertAuthenticatedAs($user);
});

it('safely consumes stored production authentication destinations', function (mixed $intended, string $expected): void {
    config([
        'app.url' => 'https://school.example.test:8443',
        'security.transport.trusted_hosts' => ['portal.example.test'],
    ]);

    $user = User::factory()->create();

    $this->actingAsGuest()
        ->withSession(['url.intended' => $intended])
        ->post('https://school.example.test:8443/login', [
            'email' => $user->email,
            'password' => 'password',
        ])
        ->assertRedirect($expected)
        ->assertSessionMissing('url.intended');

    $this->assertAuthenticatedAs($user);
})->with([
    'approved secure alias' => ['https://portal.example.test:9443/students?page=2', 'https://portal.example.test:9443/students?page=2'],
    'insecure alias and port' => ['http://portal.example.test:8080/students?page=2&search=hello%20world', 'https://school.example.test:8443/students?page=2&search=hello%20world'],
    'canonical HTTP' => ['http://school.example.test/teachers?page=2', 'https://school.example.test:8443/teachers?page=2'],
    'default HTTPS port' => ['https://school.example.test:443/students', 'https://school.example.test/students'],
    'unapproved host' => ['https://private-external.example.test/students', 'https://school.example.test:8443/dashboard'],
    'deceptive hostname' => ['https://school.example.test.private-external.example.test/students', 'https://school.example.test:8443/dashboard'],
    'userinfo' => ['https://portal.example.test@private-external.example.test/students', 'https://school.example.test:8443/dashboard'],
    'scheme-relative' => ['//private-external.example.test/students', 'https://school.example.test:8443/dashboard'],
    'unsupported scheme' => ['ftp://school.example.test/students', 'https://school.example.test:8443/dashboard'],
    'malformed port' => ['https://school.example.test:65536/students', 'https://school.example.test:8443/dashboard'],
    'fragment' => ['https://school.example.test/students#private-fragment', 'https://school.example.test:8443/dashboard'],
    'array' => [[['private-intended-marker']], 'https://school.example.test:8443/dashboard'],
    'missing destination' => [null, 'https://school.example.test:8443/dashboard'],
]);

it('preserves local intended redirect behavior', function (): void {
    config([
        'app.env' => 'local',
        'app.url' => 'http://localhost:8000',
    ]);

    $user = User::factory()->create();

    $this->actingAsGuest()
        ->withSession(['url.intended' => 'http://localhost:8000/students?page=2'])
        ->post('http://localhost:8000/login', [
            'email' => $user->email,
            'password' => 'password',
        ])
        ->assertRedirect('http://localhost:8000/students?page=2')
        ->assertSessionMissing('url.intended')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('uses canonical HTTPS URL overrides only for the current insecure request', function (): void {
    config(['security.transport.trusted_hosts' => ['portal.example.test']]);

    $this->getJson('http://portal.example.test:8080/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('route', 'https://school.example.test/__https-policy-target')
        ->assertHeaderMissing('Strict-Transport-Security');

    $this->getJson('https://portal.example.test:8443/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('route', 'https://portal.example.test:8443/__https-policy-target')
        ->assertHeader('Strict-Transport-Security', 'max-age=300');

    $this->getJson('https://private-unapproved.example.test/__https-policy-links')
        ->assertBadRequest()
        ->assertHeaderMissing('Strict-Transport-Security');

    config(['app.url' => 'https://school.example.test:9443']);

    $this->getJson('http://portal.example.test:8080/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('route', 'https://school.example.test:9443/__https-policy-target')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('normalizes the canonical host and default port without duplicating a configured base path', function (): void {
    config(['app.url' => 'HTTPS://SCHOOL.EXAMPLE.TEST:443/campus/']);

    $this->getJson('http://school.example.test/__https-policy-links')
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('url', 'https://school.example.test/campus/__https-policy-target')
        ->assertJsonPath('route', 'https://school.example.test/campus/__https-policy-target')
        ->assertJsonPath('asset', 'https://school.example.test/campus/build/transport-probe.css')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('preserves default HTTPS port normalization in absolute signed URLs', function (): void {
    config(['app.url' => 'https://school.example.test:443']);

    $response = $this->getJson('http://school.example.test/__https-policy-links')->assertOk();
    $signed = $response->json('signed');

    expect($signed)->toStartWith('https://school.example.test/__https-policy-signed?');

    $this->getJson($signed)
        ->assertOk()
        ->assertExactJson(['signed' => true]);
});

it('does not permit an approved alias or modified query to bypass absolute URL signatures', function (): void {
    config(['security.transport.trusted_hosts' => ['portal.example.test']]);

    $signed = $this->getJson('http://school.example.test/__https-policy-links')
        ->assertOk()
        ->json('signed');

    $this->getJson(str_replace('school.example.test', 'portal.example.test', $signed))
        ->assertForbidden();

    $this->getJson($signed.'&private-extra=1')
        ->assertForbidden();

    $this->getJson($signed)
        ->assertOk()
        ->assertExactJson(['signed' => true]);
});

it('rejects additional noncanonical HSTS ages without emitting an accidental clearing policy', function (string $age): void {
    config(['security.headers.hsts.max_age' => $age]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('SECURITY_HSTS_MAX_AGE');

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'leading zeros' => ['0300'],
    'multiple zero digits' => ['00'],
    'explicit plus sign' => ['+300'],
    'leading whitespace' => [' 300'],
    'trailing whitespace' => ['300 '],
    'newline' => ["300\n"],
    'non-ASCII digits' => ['٣٠٠'],
    'just above platform integer range' => [(string) PHP_INT_MAX.'0'],
]);

it('supports the maximum representable HSTS integer without truncating it', function (): void {
    config(['security.headers.hsts.max_age' => (string) PHP_INT_MAX]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(0);

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age='.PHP_INT_MAX);
});

it('rejects a missing HSTS policy rather than substituting a default at runtime', function (): void {
    config(['security.headers.hsts' => null]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('SECURITY_HSTS_ENABLED', 'SECURITY_HSTS_MAX_AGE', 'SECURITY_HSTS_INCLUDE_SUBDOMAINS');

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('distinguishes explicit clearing from disabled and malformed policies across repeated HTTPS requests', function (): void {
    config(['security.headers.hsts.max_age' => '0']);

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=0');

    config(['security.headers.hsts.enabled' => false]);

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');

    config([
        'security.headers.hsts.enabled' => true,
        'security.headers.hsts.max_age' => 'private-hsts-marker',
    ]);

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');

    config([
        'security.headers.hsts.max_age' => 300,
        'security.headers.hsts.include_subdomains' => true,
    ]);

    $this->getJson('https://school.example.test/__https-policy-target')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=300; includeSubDomains');
});
