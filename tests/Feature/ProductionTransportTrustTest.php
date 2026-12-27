<?php

use Dotenv\Dotenv;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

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

    Route::get('/__transport-trust-probe', function (Request $request) {
        return response()->json([
            'secure' => $request->isSecure(),
            'host' => $request->getHost(),
            'port' => $request->getPort(),
            'client_ip' => $request->ip(),
            'base_url' => $request->getBaseUrl(),
        ]);
    });
});

afterEach(function (): void {
    Request::setTrustedProxies([], 0);
    Request::setTrustedHosts([]);
});

it('ignores spoofed forwarding metadata when no proxy is explicitly trusted', function (): void {
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '198.51.100.99',
            'X-Forwarded-Host' => 'private-untrusted.example.test',
            'X-Forwarded-Port' => '443',
            'X-Forwarded-Prefix' => '/private-prefix',
            'Forwarded' => 'for=198.51.100.99;proto=https;host=private-untrusted.example.test',
        ])
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('host', 'school.example.test')
        ->assertJsonPath('port', 80)
        ->assertJsonPath('client_ip', '192.0.2.20')
        ->assertJsonPath('base_url', '')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('recognizes HTTPS and the originating client only through an explicitly trusted proxy', function (string $source): void {
    config(['security.transport.trusted_proxies' => [
        '203.0.113.10',
        '198.51.100.0/24',
        '2001:db8:abcd::/48',
    ]]);

    $this->withServerVariables(['REMOTE_ADDR' => $source])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '192.0.2.50',
        ])
        ->assertOk()
        ->assertJsonPath('secure', true)
        ->assertJsonPath('host', 'school.example.test')
        ->assertJsonPath('client_ip', '192.0.2.50')
        ->assertHeader('Strict-Transport-Security', 'max-age=300');
})->with([
    'exact IPv4' => ['203.0.113.10'],
    'IPv4 CIDR' => ['198.51.100.37'],
    'IPv6 CIDR' => ['2001:db8:abcd:12::5'],
]);

it('also supports explicitly trusted IPv6 addresses', function (): void {
    config(['security.transport.trusted_proxies' => ['2001:db8::10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::10'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '2001:db8::20',
        ])
        ->assertOk()
        ->assertJsonPath('secure', true)
        ->assertJsonPath('client_ip', '2001:db8::20')
        ->assertHeader('Strict-Transport-Security', 'max-age=300');
});

it('does not trust an address outside the configured proxy boundaries', function (string $source): void {
    config(['security.transport.trusted_proxies' => [
        '198.51.100.0/24',
        '2001:db8:abcd::/48',
    ]]);

    $this->withServerVariables(['REMOTE_ADDR' => $source])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '192.0.2.50',
        ])
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('client_ip', $source)
        ->assertHeaderMissing('Strict-Transport-Security');
})->with(['198.51.101.10', '2001:db8:abce::5']);

it('trusts only client address and protocol forwarding from an authorized proxy', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '192.0.2.50',
            'X-Forwarded-Host' => 'private-forwarded-host.example.test',
            'X-Forwarded-Port' => '8444',
            'X-Forwarded-Prefix' => '/private-prefix',
            'Forwarded' => 'for=198.51.100.99;proto=http;host=private-forwarded-host.example.test',
        ])
        ->assertOk()
        ->assertJsonPath('secure', true)
        ->assertJsonPath('host', 'school.example.test')
        ->assertJsonPath('port', 443)
        ->assertJsonPath('client_ip', '192.0.2.50')
        ->assertJsonPath('base_url', '')
        ->assertHeader('Strict-Transport-Security', 'max-age=300');
});

it('does not treat the standardized Forwarded header as trusted forwarding metadata', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'Forwarded' => 'for=192.0.2.50;proto=https;host=private-forwarded-host.example.test',
        ])
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('host', 'school.example.test')
        ->assertJsonPath('client_ip', '203.0.113.10')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('identifies the nearest untrusted client in a forwarded address chain', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.0/24']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '198.51.100.99, 192.0.2.50, 203.0.113.9',
        ])
        ->assertOk()
        ->assertJsonPath('client_ip', '192.0.2.50')
        ->assertJsonPath('secure', true);
});

it('preserves direct HTTPS when an untrusted client spoofs an insecure forwarded protocol', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
        ->getJson('https://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'http',
        ])
        ->assertOk()
        ->assertJsonPath('secure', true)
        ->assertHeader('Strict-Transport-Security', 'max-age=300');
});

it('never emits HSTS for a client request that a trusted proxy identifies as HTTP', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('https://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'http',
        ])
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('keeps HSTS opt-in even when the configured proxy establishes a secure request', function (): void {
    config([
        'security.transport.trusted_proxies' => ['203.0.113.10'],
        'security.headers.hsts.enabled' => false,
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
        ])
        ->assertOk()
        ->assertJsonPath('secure', true)
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('rejects unapproved production hosts including implicit subdomains', function (string $host): void {
    $this->getJson('https://'.$host.'/__transport-trust-probe')
        ->assertBadRequest()
        ->assertJsonMissingPath('secure')
        ->assertJsonMissingPath('client_ip');
})->with([
    'unrelated host' => ['private-unapproved.example.test'],
    'implicit subdomain' => ['admin.school.example.test'],
    'similar suffix' => ['school.example.test.private-unapproved.example.test'],
]);

it('allows only the canonical hostname and explicitly configured literal host aliases', function (): void {
    config(['security.transport.trusted_hosts' => ['portal.example.test']]);

    $this->getJson('https://school.example.test/__transport-trust-probe')
        ->assertOk()
        ->assertJsonPath('host', 'school.example.test');

    $this->getJson('https://PORTAL.EXAMPLE.TEST/__transport-trust-probe')
        ->assertOk()
        ->assertJsonPath('host', 'portal.example.test');

    $this->getJson('https://private-unapproved.example.test/__transport-trust-probe')
        ->assertBadRequest()
        ->assertJsonMissingPath('secure');
});

it('does not allow forwarded host injection to bypass a production host boundary', function (string $source): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => $source])
        ->getJson('http://private-unapproved.example.test/__transport-trust-probe', [
            'X-Forwarded-Host' => 'school.example.test',
            'X-Forwarded-Proto' => 'https',
        ])
        ->assertBadRequest()
        ->assertJsonMissingPath('secure');
})->with(['203.0.113.10', '192.0.2.20']);

it('preserves local and testing host compatibility without production host enforcement', function (string $environment): void {
    config(['app.env' => $environment]);

    $this->getJson('http://localhost:8000/__transport-trust-probe')
        ->assertOk()
        ->assertJsonPath('host', 'localhost')
        ->assertHeaderMissing('Strict-Transport-Security');
})->with(['local', 'testing']);

it('fails closed for invalid or blanket proxy trust settings and reports only a stable configuration label', function (mixed $proxies): void {
    config(['security.transport.trusted_proxies' => $proxies]);

    $status = Artisan::call('security:check-production', ['--require-production' => true]);
    $output = Artisan::output();

    expect($status)->toBe(1)
        ->and($output)->toContain('SECURITY_TRUSTED_PROXIES')
        ->and($output)->not->toContain('private-proxy-marker');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '192.0.2.50',
        ])
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertJsonPath('client_ip', '203.0.113.10')
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'wildcard' => [['*']],
    'double wildcard' => [['**']],
    'IPv4 blanket CIDR' => [['0.0.0.0/0']],
    'IPv6 blanket CIDR' => [['::/0']],
    'invalid IPv4 mask' => [['203.0.113.0/33']],
    'invalid IPv6 mask' => [['2001:db8::/129']],
    'invalid entry mixed with a valid proxy' => [['203.0.113.10', 'private-proxy-marker']],
    'unexpected scalar' => ['private-proxy-marker'],
    'nested entry' => [[['private-proxy-marker']]],
]);

it('rejects malformed or wildcard trusted hosts and does not permit an arbitrary host', function (mixed $hosts): void {
    config(['security.transport.trusted_hosts' => $hosts]);

    $status = Artisan::call('security:check-production', ['--require-production' => true]);
    $output = Artisan::output();

    expect($status)->toBe(1)
        ->and($output)->toContain('SECURITY_TRUSTED_HOSTS')
        ->and($output)->not->toContain('private-host-marker');

    $this->getJson('https://private-unapproved.example.test/__transport-trust-probe')
        ->assertBadRequest()
        ->assertJsonMissingPath('secure');
})->with([
    'wildcard hostname' => [['*.example.test']],
    'regular expression' => [['^.*$']],
    'URL instead of a hostname' => [['https://private-host-marker.example.test']],
    'hostname with a port' => [['portal.example.test:8443']],
    'mixed valid and invalid aliases' => [['portal.example.test', 'private-host-marker/path']],
    'unexpected scalar' => ['private-host-marker'],
    'nested entry' => [[['private-host-marker']]],
]);

it('accepts valid explicit IPv4 and IPv6 proxy allowlists and literal hostname aliases in the production preflight', function (): void {
    config([
        'security.transport.trusted_proxies' => ['203.0.113.10', '198.51.100.0/24', '2001:db8::10', '2001:db8:abcd::/48'],
        'security.transport.trusted_hosts' => ['portal.example.test', 'staff.example.test'],
    ]);

    $status = Artisan::call('security:check-production', ['--require-production' => true]);
    $output = Artisan::output();

    expect($status)->toBe(0)
        ->and(strtolower($output))->toContain('passed')
        ->and($output)->not->toContain('203.0.113.10')
        ->and($output)->not->toContain('portal.example.test');
});

it('does not retain proxy trust from an earlier request after the configured allowlist changes', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
        ])
        ->assertOk()
        ->assertJsonPath('secure', true);

    config(['security.transport.trusted_proxies' => []]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
        ])
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('does not retain a removed trusted hostname alias for later requests', function (): void {
    config(['security.transport.trusted_hosts' => ['portal.example.test']]);

    $this->getJson('https://portal.example.test/__transport-trust-probe')->assertOk();

    config(['security.transport.trusted_hosts' => []]);

    $this->getJson('https://portal.example.test/__transport-trust-probe')
        ->assertBadRequest()
        ->assertJsonMissingPath('secure');
});

it('documents explicit empty transport allowlists in both environment templates', function (string $file): void {
    $template = Dotenv::parse(file_get_contents(base_path($file)));

    expect($template)->toHaveKeys(['SECURITY_TRUSTED_PROXIES', 'SECURITY_TRUSTED_HOSTS'])
        ->and($template['SECURITY_TRUSTED_PROXIES'])->toBe('')
        ->and($template['SECURITY_TRUSTED_HOSTS'])->toBe('');
})->with(['.env.example', '.env.production.example']);

it('rejects ambiguous or unsupported trusted forwarded protocols without emitting HSTS', function (string $protocol): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('https://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => $protocol,
        ])
        ->assertBadRequest()
        ->assertJsonMissingPath('secure')
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'conflicting secure first' => ['https, http'],
    'conflicting insecure first' => ['http, https'],
    'repeated secure value' => ['https, https'],
    'legacy truthy value' => ['on'],
    'legacy numeric value' => ['1'],
    'legacy ssl value' => ['ssl'],
    'unsupported protocol' => ['private-protocol-marker'],
    'quoted protocol' => ['"https"'],
    'empty protocol' => [''],
]);

it('normalizes a single supported trusted forwarded protocol', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => ' HTTPS ',
        ])
        ->assertOk()
        ->assertJsonPath('secure', true)
        ->assertHeader('Strict-Transport-Security', 'max-age=300');
});

it('ignores ambiguous protocol values from an untrusted source without rejecting direct HTTPS', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
        ->getJson('https://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'http, https',
        ])
        ->assertOk()
        ->assertJsonPath('secure', true)
        ->assertHeader('Strict-Transport-Security', 'max-age=300');
});

it('rejects malformed host authorities before routing without reflecting confidential header values', function (string $authority): void {
    $request = Request::create('https://school.example.test/__transport-trust-probe', 'GET', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
    ]);
    $request->headers->set('Host', $authority);
    $kernel = app(Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    TestResponse::fromBaseResponse($response)
        ->assertBadRequest()
        ->assertJsonMissingPath('secure')
        ->assertDontSee('private-authority-marker')
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'out of range port' => ['school.example.test:65536'],
    'zero port' => ['school.example.test:0'],
    'negative port' => ['school.example.test:-1'],
    'non-numeric port' => ['school.example.test:private-authority-marker'],
    'multiple authorities' => ['school.example.test, private-authority-marker.example.test'],
    'userinfo' => ['private-authority-marker@school.example.test'],
    'path injection' => ['school.example.test/private-authority-marker'],
    'empty host' => [''],
]);

it('allows an explicit valid port on a canonical production host', function (): void {
    $this->getJson('https://school.example.test:8443/__transport-trust-probe')
        ->assertOk()
        ->assertJsonPath('host', 'school.example.test')
        ->assertJsonPath('port', 8443);
});

it('rejects valid aliases when the canonical application URL is invalid', function (): void {
    config([
        'app.url' => 'http://school.example.test',
        'security.transport.trusted_hosts' => ['portal.example.test'],
    ]);

    $this->getJson('https://portal.example.test/__transport-trust-probe')
        ->assertBadRequest()
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('keeps only the canonical host if any configured alias is invalid', function (): void {
    config(['security.transport.trusted_hosts' => ['portal.example.test', '']]);

    $this->getJson('https://portal.example.test/__transport-trust-probe')
        ->assertBadRequest()
        ->assertHeaderMissing('Strict-Transport-Security');

    $this->getJson('https://school.example.test/__transport-trust-probe')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=300');
});

it('fails closed for non-list or malformed proxy configurations', function (array $proxies): void {
    config(['security.transport.trusted_proxies' => $proxies]);

    expect(Artisan::call('security:check-production', ['--require-production' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('SECURITY_TRUSTED_PROXIES');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__transport-trust-probe', [
            'X-Forwarded-Proto' => 'https',
        ])
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'associative list' => [['proxy' => '203.0.113.10']],
    'empty entry' => [['203.0.113.10', '']],
    'framework shortcut' => [['203.0.113.10', 'private_ranges']],
    'server variable shortcut' => [['203.0.113.10', 'REMOTE_ADDR']],
    'boolean entry' => [['203.0.113.10', true]],
    'noncanonical mask' => [['203.0.113.10/032']],
    'control character' => [["203.0.113.10\n"]],
]);

it('honors exact address prefix lengths without trusting adjacent peers', function (string $proxy, string $trusted, string $untrusted): void {
    config(['security.transport.trusted_proxies' => [$proxy]]);

    $this->withServerVariables(['REMOTE_ADDR' => $trusted])
        ->getJson('http://school.example.test/__transport-trust-probe', ['X-Forwarded-Proto' => 'https'])
        ->assertOk()
        ->assertJsonPath('secure', true);

    $this->withServerVariables(['REMOTE_ADDR' => $untrusted])
        ->getJson('http://school.example.test/__transport-trust-probe', ['X-Forwarded-Proto' => 'https'])
        ->assertOk()
        ->assertJsonPath('secure', false)
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'IPv4 host prefix' => ['203.0.113.10/32', '203.0.113.10', '203.0.113.11'],
    'IPv6 host prefix' => ['2001:db8::10/128', '2001:db8::10', '2001:db8::11'],
]);

it('applies HSTS on recognized HTTPS errors but not on spoofed HTTP errors', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('http://school.example.test/__missing-transport-route', ['X-Forwarded-Proto' => 'https'])
        ->assertNotFound()
        ->assertHeader('Strict-Transport-Security', 'max-age=300');

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
        ->getJson('http://school.example.test/__missing-transport-route', ['X-Forwarded-Proto' => 'https'])
        ->assertNotFound()
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('removes an application-supplied HSTS header when transport policy does not allow it', function (bool $enabled, string $scheme): void {
    config(['security.headers.hsts.enabled' => $enabled]);

    Route::get('/__transport-hsts-override', fn () => response('ok')
        ->header('Strict-Transport-Security', 'max-age=999'));

    $this->get($scheme.'://school.example.test/__transport-hsts-override')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'HTTP even when enabled' => [true, 'http'],
    'HTTPS when disabled' => [false, 'https'],
]);

it('rejects missing or repeated production Host headers', function (array $values): void {
    $request = Request::create('https://school.example.test/__transport-trust-probe', 'GET', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
    ]);

    $request->headers->set('Host', $values);
    $kernel = app(Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    TestResponse::fromBaseResponse($response)
        ->assertBadRequest()
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'missing header' => [[]],
    'duplicate header' => [['school.example.test', 'school.example.test']],
]);

it('rejects multiple separate forwarded protocol header values from a trusted proxy', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $request = Request::create('https://school.example.test/__transport-trust-probe', 'GET', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'REMOTE_ADDR' => '203.0.113.10',
    ]);

    $request->headers->set('X-Forwarded-Proto', ['https', 'http']);
    $kernel = app(Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    TestResponse::fromBaseResponse($response)
        ->assertBadRequest()
        ->assertHeaderMissing('Strict-Transport-Security');
});
