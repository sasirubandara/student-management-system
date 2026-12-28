<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\ProductionCsrfPolicy;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Support\ProductionSessionFixture;
use Tests\TestCase;

const PRODUCTION_CSRF_ORIGIN = 'https://school.example.test';

/**
 * Use the actual encrypted cookie emitted by the HTTP kernel, rather than
 * injecting a token into the session store or bypassing CSRF middleware.
 *
 * @return array{token: string, id: string, cookie: string, xsrf: string}
 */
function startProductionCsrfBrowser(TestCase $test, string $origin = PRODUCTION_CSRF_ORIGIN): array
{
    $response = $test->getJson($origin.'/__production-csrf-probe')->assertOk();

    $session = $response->getCookie('sms-csrf-boundary-test', false);
    $xsrf = $response->getCookie('XSRF-TOKEN', false);

    expect($session)->not->toBeNull()
        ->and($xsrf)->not->toBeNull()
        ->and($response->json('token'))->toBeString()
        ->and($response->json('session_id'))->toBeString();

    return [
        'token' => $response->json('token'),
        'id' => $response->json('session_id'),
        'cookie' => $session->getValue(),
        'xsrf' => $xsrf->getValue(),
    ];
}

function resumeProductionCsrfBrowser(TestCase $test, string $cookie): void
{
    // Simulate a new request lifecycle without retaining a previously
    // authenticated guard or in-memory session attributes.
    ProductionSessionFixture::resetServices();
    $test->withCredentials()->withUnencryptedCookie('sms-csrf-boundary-test', $cookie);
}

/**
 * @return array{token: string, id: string, cookie: string}
 */
function loginProductionCsrfBrowser(TestCase $test, User $user, array $browser): array
{
    resumeProductionCsrfBrowser($test, $browser['cookie']);

    $response = $test->post(PRODUCTION_CSRF_ORIGIN.'/login', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
        'remember' => true,
        '_token' => $browser['token'],
    ])->assertRedirect(PRODUCTION_CSRF_ORIGIN.'/dashboard');

    $test->assertAuthenticatedAs($user, 'web');
    $session = $response->getCookie('sms-csrf-boundary-test', false);

    expect($session)->not->toBeNull();

    return [
        'token' => app('session.store')->token(),
        'id' => app('session.store')->getId(),
        'cookie' => $session->getValue(),
    ];
}

beforeEach(function (): void {
    Request::setTrustedProxies([], 0);
    Request::setTrustedHosts([]);

    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.url' => PRODUCTION_CSRF_ORIGIN,
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.previous_keys' => [],
        'security.transport.trusted_proxies' => [],
        'security.transport.trusted_hosts' => ['portal.example.test'],
        'security.headers.hsts.enabled' => true,
        'security.headers.hsts.max_age' => 300,
        'security.headers.hsts.include_subdomains' => false,
        ...ProductionSessionFixture::configuration('sms-csrf-boundary-test'),
    ]);

    ProductionSessionFixture::resetServices();

    // Laravel normally skips request-forgery checks while running unit tests.
    // Switch the application environment binding as well as its configuration,
    // keeping the database, cache and all other test infrastructure isolated.
    $this->app->instance('env', 'production');

    expect($this->app->runningUnitTests())->toBeFalse()
        ->and(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    Route::get('/__production-csrf-probe', function (Request $request) {
        return response()->json([
            'token' => $request->session()->token(),
            'session_id' => $request->session()->getId(),
        ]);
    })->middleware('web');

    Route::match(['POST', 'PUT', 'PATCH', 'DELETE'], '/__production-csrf-mutation', function (Request $request) {
        $request->session()->put('csrf_probe_mutation', true);

        return response()->json(['mutation' => true]);
    })->middleware('web');
});

afterEach(function (): void {
    $this->app->instance('env', 'testing');
    Request::setTrustedProxies([], 0);
    Request::setTrustedHosts([]);
});

it('requires a matching session token even when production fetch metadata claims same-origin', function (string $method, string $tokenType): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $payload = match ($tokenType) {
        'wrong' => ['_token' => 'private-csrf-rejection-marker'],
        'array' => ['_token' => ['private-csrf-rejection-marker']],
        default => [],
    };

    $this->json($method, PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', $payload, [
        'Sec-Fetch-Site' => 'same-origin',
        'Origin' => PRODUCTION_CSRF_ORIGIN,
    ])->assertStatus(419)
        ->assertJsonMissingPath('mutation')
        ->assertDontSee('private-csrf-rejection-marker');

    expect(app('session.store')->has('csrf_probe_mutation'))->toBeFalse();
})->with([
    'POST missing token' => ['POST', 'missing'],
    'POST wrong token' => ['POST', 'wrong'],
    'POST malformed token' => ['POST', 'array'],
    'PUT missing token' => ['PUT', 'missing'],
    'PATCH wrong token' => ['PATCH', 'wrong'],
    'DELETE missing token' => ['DELETE', 'missing'],
]);

it('rejects a token provided only in the URL query rather than a form body or CSRF header', function (): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation?_token='.$browser['token'])
        ->assertStatus(419)
        ->assertJsonMissingPath('mutation')
        ->assertDontSee($browser['token']);

    expect(app('session.store')->has('csrf_probe_mutation'))->toBeFalse();
});

it('rejects explicit foreign or ambiguous production origin metadata even with a valid token', function (array $headers): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', [
        '_token' => $browser['token'],
    ], $headers)->assertForbidden()
        ->assertJsonMissingPath('mutation')
        ->assertDontSee('private-csrf-rejection-marker')
        ->assertDontSee($browser['token']);

    expect(app('session.store')->has('csrf_probe_mutation'))->toBeFalse();
})->with([
    'cross-site fetch metadata' => [['Sec-Fetch-Site' => 'cross-site']],
    'same-site is not the same origin' => [['Sec-Fetch-Site' => 'same-site']],
    'unexpected fetch metadata' => [['Sec-Fetch-Site' => 'private-csrf-rejection-marker']],
    'ambiguous fetch metadata' => [['Sec-Fetch-Site' => 'same-origin, cross-site']],
    'foreign origin' => [['Origin' => 'https://private-csrf-rejection-marker.example.test']],
    'approved alias is still a different origin' => [['Origin' => 'https://portal.example.test']],
    'different scheme' => [['Origin' => 'http://school.example.test']],
    'different port' => [['Origin' => 'https://school.example.test:8443']],
    'opaque origin' => [['Origin' => 'null']],
    'origin contains a path' => [['Origin' => 'https://school.example.test/private-csrf-rejection-marker']],
    'multiple origins' => [['Origin' => 'https://school.example.test https://private-csrf-rejection-marker.example.test']],
    'contradictory same-origin claim' => [['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://private-csrf-rejection-marker.example.test']],
]);

it('does not accept production mutations over unrecognized HTTP even with a valid token', function (array $headers): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
        ->postJson('http://school.example.test/__production-csrf-mutation', [
            '_token' => $browser['token'],
        ], $headers)
        ->assertForbidden()
        ->assertHeaderMissing('Strict-Transport-Security')
        ->assertJsonMissingPath('mutation');

    expect(app('session.store')->has('csrf_probe_mutation'))->toBeFalse();
})->with([
    'direct HTTP' => [[]],
    'spoofed HTTPS forwarding' => [['X-Forwarded-Proto' => 'https', 'Sec-Fetch-Site' => 'same-origin']],
]);

it('still rejects missing or mismatched tokens when browser origin metadata is absent', function (array $payload): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', $payload)
        ->assertStatus(419)
        ->assertJsonMissingPath('mutation');

    expect(app('session.store')->has('csrf_probe_mutation'))->toBeFalse();
})->with([
    'missing' => [[]],
    'wrong' => [['_token' => 'wrong-token']],
    'array' => [['_token' => ['wrong-token']]],
]);

it('accepts valid form and header CSRF tokens on genuine HTTPS', function (string $source, array $metadata): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $payload = $source === 'body' ? ['_token' => $browser['token']] : [];
    $headers = match ($source) {
        'header' => ['X-CSRF-TOKEN' => $browser['token']],
        'encrypted-cookie-header' => ['X-XSRF-TOKEN' => $browser['xsrf']],
        default => [],
    };

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', $payload, [...$metadata, ...$headers])
        ->assertOk()
        ->assertExactJson(['mutation' => true])
        ->assertHeader('Strict-Transport-Security', 'max-age=300');

    expect(app('session.store')->get('csrf_probe_mutation'))->toBeTrue();
})->with([
    'form without metadata' => ['body', []],
    'form with matching origin' => ['body', ['Origin' => PRODUCTION_CSRF_ORIGIN, 'Sec-Fetch-Site' => 'same-origin']],
    'plain CSRF header' => ['header', []],
    'encrypted XSRF header' => ['encrypted-cookie-header', []],
    'explicit default HTTPS port' => ['body', ['Origin' => 'https://school.example.test:443']],
]);

it('accepts a valid token from the actual approved alias origin', function (): void {
    $origin = 'https://portal.example.test:8443';
    $browser = startProductionCsrfBrowser($this, $origin);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->postJson($origin.'/__production-csrf-mutation', [
        '_token' => $browser['token'],
    ], ['Origin' => $origin, 'Sec-Fetch-Site' => 'same-origin'])
        ->assertOk()
        ->assertExactJson(['mutation' => true]);
});

it('accepts valid CSRF tokens through a trusted TLS-terminating proxy', function (): void {
    config(['security.transport.trusted_proxies' => ['203.0.113.10']]);

    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->postJson('http://school.example.test/__production-csrf-mutation', [
            '_token' => $browser['token'],
        ], [
            'X-Forwarded-Proto' => 'https',
            'Origin' => PRODUCTION_CSRF_ORIGIN,
            'Sec-Fetch-Site' => 'same-origin',
        ])
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=300');
});

it('rejects login CSRF before authenticating or issuing remembered credentials and audit events', function (): void {
    $user = User::factory()->create(['password' => 'OriginalPassword123!']);
    $originalRememberToken = $user->getRememberToken();
    $auditCount = AuditLog::count();

    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $response = $this->postJson(PRODUCTION_CSRF_ORIGIN.'/login', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
        'remember' => true,
    ], ['Sec-Fetch-Site' => 'same-origin']);

    $response->assertStatus(419)
        ->assertDontSee('OriginalPassword123!');

    $this->assertGuest('web');

    expect($user->fresh()->getRememberToken())->toBe($originalRememberToken)
        ->and(AuditLog::count())->toBe($auditCount)
        ->and($response->getCookie(Auth::guard('web')->getRecallerName(), false))->toBeNull();
});

it('rejects logout CSRF without destroying the authenticated database session or recording logout', function (): void {
    $user = User::factory()->create(['password' => 'OriginalPassword123!']);
    $browser = loginProductionCsrfBrowser($this, $user, startProductionCsrfBrowser($this));
    $auditCount = AuditLog::count();
    $rememberToken = $user->fresh()->getRememberToken();

    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/logout', [], ['Sec-Fetch-Site' => 'same-origin'])
        ->assertStatus(419);

    expect(DB::table('sessions')->where('id', $browser['id'])->where('user_id', $user->id)->exists())->toBeTrue()
        ->and($user->fresh()->getRememberToken())->toBe($rememberToken)
        ->and(AuditLog::count())->toBe($auditCount);
});

it('rejects password-change CSRF without changing credentials or revoking existing sessions and API tokens', function (): void {
    $user = User::factory()->create(['password' => 'OriginalPassword123!']);
    $browser = loginProductionCsrfBrowser($this, $user, startProductionCsrfBrowser($this));
    $user->createToken('existing-token', ['read']);
    $before = $user->fresh();
    $auditCount = AuditLog::count();

    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->putJson(PRODUCTION_CSRF_ORIGIN.'/profile/password', [
        'current_password' => 'OriginalPassword123!',
        'password' => 'UpdatedPassword456!',
        'password_confirmation' => 'UpdatedPassword456!',
        '_token' => 'private-csrf-rejection-marker',
    ], ['Sec-Fetch-Site' => 'same-origin'])
        ->assertStatus(419)
        ->assertDontSee('private-csrf-rejection-marker')
        ->assertDontSee('UpdatedPassword456!');

    $after = $user->fresh();

    expect($after->password)->toBe($before->password)
        ->and($after->auth_version)->toBe($before->auth_version)
        ->and($after->getRememberToken())->toBe($before->getRememberToken())
        ->and($after->tokens()->count())->toBe(1)
        ->and(AuditLog::count())->toBe($auditCount)
        ->and(DB::table('sessions')->where('id', $browser['id'])->exists())->toBeTrue();
});

it('rotates session identifiers and CSRF tokens on legitimate login and rejects replay of the pre-login token', function (): void {
    $user = User::factory()->create(['password' => 'OriginalPassword123!']);
    $guest = startProductionCsrfBrowser($this);
    $browser = loginProductionCsrfBrowser($this, $user, $guest);

    expect($browser['id'])->not->toBe($guest['id'])
        ->and($browser['token'])->not->toBe($guest['token'])
        ->and(DB::table('sessions')->where('id', $guest['id'])->exists())->toBeFalse();

    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/logout', [
        '_token' => $guest['token'],
    ], ['Sec-Fetch-Site' => 'same-origin'])->assertStatus(419);

    expect(DB::table('sessions')->where('id', $browser['id'])->where('user_id', $user->id)->exists())->toBeTrue();
});

it('preserves legitimate password change, CSRF rotation, token revocation and logout', function (): void {
    $user = User::factory()->create(['password' => 'OriginalPassword123!']);
    $browser = loginProductionCsrfBrowser($this, $user, startProductionCsrfBrowser($this));
    $user->createToken('existing-token', ['read']);

    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $response = $this->put(PRODUCTION_CSRF_ORIGIN.'/profile/password', [
        'current_password' => 'OriginalPassword123!',
        'password' => 'UpdatedPassword456!',
        'password_confirmation' => 'UpdatedPassword456!',
        '_token' => $browser['token'],
    ])->assertRedirect(PRODUCTION_CSRF_ORIGIN.'/profile');

    $this->assertAuthenticatedAs($user, 'web');
    $session = $response->getCookie('sms-csrf-boundary-test', false);
    $token = app('session.store')->token();
    $id = app('session.store')->getId();

    expect($session)->not->toBeNull()
        ->and($token)->not->toBe($browser['token'])
        ->and($id)->not->toBe($browser['id'])
        ->and(Hash::check('UpdatedPassword456!', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0)
        ->and(DB::table('sessions')->where('id', $browser['id'])->exists())->toBeFalse();

    resumeProductionCsrfBrowser($this, $session->getValue());

    $this->post(PRODUCTION_CSRF_ORIGIN.'/logout', ['_token' => $token])
        ->assertRedirect(PRODUCTION_CSRF_ORIGIN.'/login');

    $this->assertGuest('web');

    expect(app('session.store')->token())->not->toBe($token)
        ->and(DB::table('sessions')->where('id', $id)->exists())->toBeFalse();
});

it('keeps stateless API validation and bearer authentication independent of production web CSRF', function (): void {
    $response = $this->postJson(PRODUCTION_CSRF_ORIGIN.'/api/v1/auth/token', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password']);

    expect($response->headers->getCookies())->toBe([]);

    $user = User::factory()->create();
    $token = $user->createToken('stateless-token', ['read'])->plainTextToken;

    $response = $this->withToken($token)
        ->getJson(PRODUCTION_CSRF_ORIGIN.'/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);

    expect($response->headers->getCookies())->toBe([])
        ->and(DB::table('sessions')->count())->toBe(0);
});

it('preserves valid local HTTP form-token compatibility', function (): void {
    config([
        'app.env' => 'local',
        'app.url' => 'http://localhost:8000',
        'session.secure' => false,
    ]);
    $this->app->instance('env', 'local');
    ProductionSessionFixture::resetServices();

    $browser = startProductionCsrfBrowser($this, 'http://localhost:8000');
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->postJson('http://localhost:8000/__production-csrf-mutation', [
        '_token' => $browser['token'],
    ])->assertOk()->assertExactJson(['mutation' => true]);
});

it('rejects explicit foreign or malformed referrer metadata without leaking its value', function (array $headers): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', [
        '_token' => $browser['token'],
    ], $headers)->assertForbidden()
        ->assertJsonMissingPath('mutation')
        ->assertDontSee('private-csrf-edge-marker')
        ->assertDontSee($browser['token']);

    expect(app('session.store')->has('csrf_probe_mutation'))->toBeFalse();
})->with([
    'foreign host' => [['Referer' => 'https://private-csrf-edge-marker.example.test/form']],
    'approved alias but wrong origin' => [['Referer' => 'https://portal.example.test/form']],
    'deceptive suffix' => [['Referer' => 'https://school.example.test.private-csrf-edge-marker.example.test/form']],
    'wrong port' => [['Referer' => 'https://school.example.test:8443/form']],
    'wrong scheme' => [['Referer' => 'http://school.example.test/form']],
    'userinfo' => [['Referer' => 'https://private-csrf-edge-marker@school.example.test/form']],
    'backslash' => [['Referer' => 'https://school.example.test\private-csrf-edge-marker']],
    'fragment' => [['Referer' => 'https://school.example.test/form#private-csrf-edge-marker']],
    'combined values' => [['Referer' => 'https://school.example.test/form, https://private-csrf-edge-marker.example.test']],
    'relative URL' => [['Referer' => '/private-csrf-edge-marker']],
    'conflicting origin and referrer' => [['Origin' => PRODUCTION_CSRF_ORIGIN, 'Referer' => 'https://private-csrf-edge-marker.example.test/form']],
]);

it('accepts same-origin referrers with a path or query and a matching session token', function (array $headers): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', [
        '_token' => $browser['token'],
    ], $headers)->assertOk()->assertExactJson(['mutation' => true]);
})->with([
    'normal page referrer' => [['Referer' => 'https://school.example.test/profile?tab=security']],
    'default HTTPS port' => [['Referer' => 'https://school.example.test:443/profile']],
    'matching origin and referrer' => [['Origin' => PRODUCTION_CSRF_ORIGIN, 'Referer' => PRODUCTION_CSRF_ORIGIN.'/profile']],
    'origin-only referrer' => [['Referer' => PRODUCTION_CSRF_ORIGIN]],
]);

it('rejects conflicting or malformed CSRF credentials regardless of token source precedence', function (string $scenario): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $url = PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation';
    $payload = ['_token' => $browser['token']];
    $headers = [];
    $marker = 'private-csrf-edge-marker';

    match ($scenario) {
        'body valid header wrong' => $headers['X-CSRF-TOKEN'] = $marker,
        'body wrong header valid' => [$payload['_token'] = $marker, $headers['X-CSRF-TOKEN'] = $browser['token']],
        'body null header valid' => [$payload['_token'] = null, $headers['X-CSRF-TOKEN'] = $browser['token']],
        'body valid encrypted wrong' => $headers['X-XSRF-TOKEN'] = $marker,
        'plain valid encrypted wrong' => [$payload = [], $headers = ['X-CSRF-TOKEN' => $browser['token'], 'X-XSRF-TOKEN' => $marker]],
        'encrypted valid plain wrong' => [$payload = [], $headers = ['X-CSRF-TOKEN' => $marker, 'X-XSRF-TOKEN' => $browser['xsrf']]],
        'query also supplied' => $url .= '?_token='.$marker,
        'combined plain header' => [$payload = [], $headers['X-CSRF-TOKEN'] = $browser['token'].', '.$browser['token']],
    };

    $this->postJson($url, $payload, $headers)->assertStatus(419)
        ->assertJsonMissingPath('mutation')
        ->assertDontSee($marker)
        ->assertDontSee($browser['token']);

    expect(app('session.store')->has('csrf_probe_mutation'))->toBeFalse();
})->with([
    'body valid header wrong',
    'body wrong header valid',
    'body null header valid',
    'body valid encrypted wrong',
    'plain valid encrypted wrong',
    'encrypted valid plain wrong',
    'query also supplied',
    'combined plain header',
]);

it('accepts consistent form and both supported header credentials together', function (): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', [
        '_token' => $browser['token'],
    ], [
        'X-CSRF-TOKEN' => $browser['token'],
        'X-XSRF-TOKEN' => $browser['xsrf'],
        'Origin' => PRODUCTION_CSRF_ORIGIN,
        'Referer' => PRODUCTION_CSRF_ORIGIN.'/profile',
    ])->assertOk()->assertExactJson(['mutation' => true]);
});

it('rejects duplicate origin and token header fields even if their values match', function (): void {
    $policy = app(ProductionCsrfPolicy::class);
    $request = Request::create(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', 'POST');
    $request->headers->set('Origin', [PRODUCTION_CSRF_ORIGIN, PRODUCTION_CSRF_ORIGIN]);

    expect($policy->allowsMutationOrigin($request))->toBeFalse();

    $request->headers->remove('Origin');
    $request->headers->set('Referer', [PRODUCTION_CSRF_ORIGIN, PRODUCTION_CSRF_ORIGIN]);

    expect($policy->allowsMutationOrigin($request))->toBeFalse();

    $request->headers->remove('Referer');
    $request->headers->set('Sec-Fetch-Site', ['same-origin', 'same-origin']);

    expect($policy->allowsMutationOrigin($request))->toBeFalse();

    $request->headers->set('X-CSRF-TOKEN', ['test-token', 'test-token']);

    expect($policy->tokenFromRequest($request, false))->toBeNull();

    $request->headers->remove('X-CSRF-TOKEN');
    $request->headers->set('X-XSRF-TOKEN', ['encrypted-token', 'encrypted-token']);

    expect($policy->tokenFromRequest($request, false))->toBeNull();
});

it('accepts previous-key XSRF cookies only when their cookie namespace is valid', function (string $namespace, int $status): void {
    $previousKey = str_repeat('p', 32);
    config(['app.previous_keys' => ['base64:'.base64_encode($previousKey)]]);
    app('encrypter')->previousKeys([$previousKey]);

    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $oldEncrypter = new Encrypter($previousKey, 'AES-256-CBC');
    $token = $oldEncrypter->encrypt(CookieValuePrefix::create($namespace, $previousKey).$browser['token'], false);

    $response = $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', [], [
        'X-XSRF-TOKEN' => $token,
    ])->assertStatus($status);

    expect(app('session.store')->has('csrf_probe_mutation'))->toBe($status === 200);

    if ($status === 419) {
        $response->assertDontSee($token)->assertJsonMissingPath('mutation');
    }
})->with([
    'correct previous-key namespace' => ['XSRF-TOKEN', 200],
    'incorrect previous-key namespace' => ['sms-csrf-boundary-test', 419],
]);

it('rejects a validly encrypted current-key token from another cookie namespace', function (): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $encrypter = app('encrypter');
    $wrongCookie = $encrypter->encrypt(CookieValuePrefix::create('sms-csrf-boundary-test', $encrypter->getKey()).$browser['token'], false);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', [], [
        'X-XSRF-TOKEN' => $wrongCookie,
    ])->assertStatus(419)->assertJsonMissingPath('mutation');

    expect(app('session.store')->has('csrf_probe_mutation'))->toBeFalse();
});

it('requires CSRF verification for method-spoofed form submissions', function (): void {
    $browser = startProductionCsrfBrowser($this);
    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->post(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', [
        '_method' => 'PATCH',
    ], ['Sec-Fetch-Site' => 'same-origin'])->assertStatus(419);

    expect(app('session.store')->has('csrf_probe_mutation'))->toBeFalse();

    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $this->post(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', [
        '_method' => 'PATCH',
        '_token' => $browser['token'],
    ])->assertOk()->assertExactJson(['mutation' => true]);
});

it('isolates CSRF tokens between independent browser sessions and accepts their own fresh tokens', function (): void {
    $first = startProductionCsrfBrowser($this);

    // A new browser does not carry the first browser's encrypted session cookie.
    ProductionSessionFixture::resetServices();
    $this->withCredentials()->withUnencryptedCookie('sms-csrf-boundary-test', '');
    $second = startProductionCsrfBrowser($this);

    expect($second['id'])->not->toBe($first['id'])
        ->and($second['token'])->not->toBe($first['token']);

    resumeProductionCsrfBrowser($this, $second['cookie']);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', [], [
        'X-XSRF-TOKEN' => $first['xsrf'],
    ])->assertStatus(419)->assertJsonMissingPath('mutation');

    resumeProductionCsrfBrowser($this, $second['cookie']);

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/__production-csrf-mutation', [], [
        'X-XSRF-TOKEN' => $second['xsrf'],
    ])->assertOk()->assertExactJson(['mutation' => true]);

    expect(DB::table('sessions')->whereIn('id', [$first['id'], $second['id']])->count())->toBe(2);
});

it('rejects a pre-password-change token on the new authenticated session without logging out the account', function (): void {
    $user = User::factory()->create(['password' => 'OriginalPassword123!']);
    $browser = loginProductionCsrfBrowser($this, $user, startProductionCsrfBrowser($this));

    resumeProductionCsrfBrowser($this, $browser['cookie']);

    $response = $this->put(PRODUCTION_CSRF_ORIGIN.'/profile/password', [
        'current_password' => 'OriginalPassword123!',
        'password' => 'UpdatedPassword456!',
        'password_confirmation' => 'UpdatedPassword456!',
        '_token' => $browser['token'],
    ])->assertRedirect(PRODUCTION_CSRF_ORIGIN.'/profile');

    $cookie = $response->getCookie('sms-csrf-boundary-test', false);
    $freshId = app('session.store')->getId();
    $freshToken = app('session.store')->token();
    $auditCount = AuditLog::count();

    expect($cookie)->not->toBeNull()
        ->and($freshToken)->not->toBe($browser['token']);

    resumeProductionCsrfBrowser($this, $cookie->getValue());

    $this->postJson(PRODUCTION_CSRF_ORIGIN.'/logout', [
        '_token' => $browser['token'],
    ], ['Sec-Fetch-Site' => 'same-origin'])->assertStatus(419);

    expect(AuditLog::count())->toBe($auditCount)
        ->and(DB::table('sessions')->where('id', $freshId)->where('user_id', $user->id)->exists())->toBeTrue();

    resumeProductionCsrfBrowser($this, $cookie->getValue());

    $this->post(PRODUCTION_CSRF_ORIGIN.'/logout', ['_token' => $freshToken])
        ->assertRedirect(PRODUCTION_CSRF_ORIGIN.'/login');

    $this->assertGuest('web');
});
