<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

it('applies baseline security headers to the public home page', function (): void {
    $this->actingAsGuest()
        ->get('/')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader(
            'Referrer-Policy',
            'strict-origin-when-cross-origin'
        )
        ->assertHeader(
            'Permissions-Policy',
            'camera=(), microphone=(), geolocation=()'
        );
});

it('applies security headers to the login page', function (): void {
    $this->actingAsGuest()
        ->get(route('login'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');
});

it('applies security headers to authenticated application pages', function (): void {
    $user = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader(
            'Referrer-Policy',
            'strict-origin-when-cross-origin'
        );
});

it('preserves authentication redirects while applying security headers', function (): void {
    $this->actingAsGuest()
        ->get(route('dashboard'))
        ->assertRedirect(route('login'))
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');
});

it('applies security headers to successful API responses', function (): void {
    $this->actingAsGuest();

    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $token = $user->createToken(
        'security-headers-test',
        ['read'],
        now()->addDay()
    )->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/students')
        ->assertOk()
        ->assertJsonStructure(['data'])
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');
});

it('applies security headers to unauthenticated API responses', function (): void {
    $this->actingAsGuest()
        ->getJson('/api/v1/students')
        ->assertUnauthorized()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('applies security headers to forbidden API responses', function (): void {
    $this->actingAsGuest();

    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => false,
    ]);

    $token = $user->createToken(
        'inactive-security-headers-test',
        ['read'],
        now()->addDay()
    )->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/students')
        ->assertForbidden()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('applies baseline security headers to not found responses', function (): void {
    $this->get('/security-headers-nonexistent-page')
        ->assertNotFound()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');
});

it('does not send HSTS over ordinary HTTP connections', function (): void {
    config([
        'security.headers.hsts.enabled' => true,
        'security.headers.hsts.max_age' => 31536000,
    ]);

    $this->get('http://localhost/up')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('does not send HSTS when the policy is disabled', function (): void {
    config([
        'security.headers.hsts.enabled' => false,
    ]);

    $this->get('https://localhost/up')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('applies HSTS to secure requests when explicitly enabled', function (): void {
    config([
        'security.headers.hsts.enabled' => true,
        'security.headers.hsts.max_age' => 31536000,
        'security.headers.hsts.include_subdomains' => false,
    ]);

    $this->get('https://localhost/up')
        ->assertOk()
        ->assertHeader(
            'Strict-Transport-Security',
            'max-age=31536000'
        );
});

it('does not enforce a content security policy by default', function (): void {
    $this->get('/up')
        ->assertOk()
        ->assertHeaderMissing('Content-Security-Policy');
});

it('supports an explicitly configured report only content security policy', function (): void {
    $policy = "default-src 'self'; object-src 'none'; base-uri 'self'";

    config([
        'security.headers.csp.report_only' => $policy,
    ]);

    $this->get('/up')
        ->assertOk()
        ->assertHeader(
            'Content-Security-Policy-Report-Only',
            $policy
        )
        ->assertHeaderMissing('Content-Security-Policy');
});

it('preserves response specific content and caching headers', function (): void {
    Route::get('/security-header-test-download', function () {
        return response()->streamDownload(
            function (): void {
                echo 'student_number,name';
            },
            'test.csv',
            [
                'Content-Type' => 'text/csv',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    });

    $response = $this->get('/security-header-test-download');

    $response
        ->assertOk()
        ->assertDownload('test.csv')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');

    expect($response->headers->get('Content-Type'))
        ->toStartWith('text/csv')
        ->and($response->headers->hasCacheControlDirective('private'))
        ->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('no-store'))
        ->toBeTrue();
});

it('supports explicitly enabled HSTS subdomain protection', function (): void {
    config([
        'security.headers.hsts.enabled' => true,
        'security.headers.hsts.max_age' => 31536000,
        'security.headers.hsts.include_subdomains' => true,
    ]);

    $this->get('https://localhost/up')
        ->assertOk()
        ->assertHeader(
            'Strict-Transport-Security',
            'max-age=31536000; includeSubDomains'
        );
});

it('supports a custom HSTS maximum age', function (): void {
    config([
        'security.headers.hsts.enabled' => true,
        'security.headers.hsts.max_age' => 300,
        'security.headers.hsts.include_subdomains' => false,
    ]);

    $this->get('https://localhost/up')
        ->assertOk()
        ->assertHeader(
            'Strict-Transport-Security',
            'max-age=300'
        );
});

it('supports clearing an existing HSTS policy', function (): void {
    config([
        'security.headers.hsts.enabled' => true,
        'security.headers.hsts.max_age' => 0,
        'security.headers.hsts.include_subdomains' => false,
    ]);

    $this->get('https://localhost/up')
        ->assertOk()
        ->assertHeader(
            'Strict-Transport-Security',
            'max-age=0'
        );
});

it('does not include a report only CSP header when unconfigured', function (): void {
    config([
        'security.headers.csp.report_only' => null,
    ]);

    $this->get('/up')
        ->assertOk()
        ->assertHeaderMissing('Content-Security-Policy-Report-Only')
        ->assertHeaderMissing('Content-Security-Policy');
});

it('ignores a blank report only content security policy', function (): void {
    config([
        'security.headers.csp.report_only' => '   ',
    ]);

    $this->get('/up')
        ->assertOk()
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');
});

it('supports configured baseline security header values', function (): void {
    config([
        'security.headers.frame_options' => 'SAMEORIGIN',
        'security.headers.referrer_policy' => 'no-referrer',
        'security.headers.permissions_policy' => 'camera=(), microphone=()',
    ]);

    $this->get('/up')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader(
            'Permissions-Policy',
            'camera=(), microphone=()'
        );
});

it('applies security headers to validation error responses', function (): void {
    $this->actingAsGuest();

    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $token = $user->createToken(
        'validation-security-headers-test',
        ['read'],
        now()->addDay()
    )->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/students?per_page=1000')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page'])
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');
});

it('applies security headers to method not allowed responses', function (): void {
    $this->actingAsGuest()
        ->postJson('/api/v1/students')
        ->assertStatus(405)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');
});

it('applies security headers to internal server error responses', function (): void {
    config(['app.debug' => false]);

    Route::get('/security-header-test-error', function () {
        abort(500);
    });

    $this->getJson('/security-header-test-error')
        ->assertStatus(500)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader(
            'Referrer-Policy',
            'strict-origin-when-cross-origin'
        );
});

it('preserves the original JSON response body and status', function (): void {
    Route::get('/security-header-test-json', function () {
        return response()->json([
            'status' => 'success',
            'message' => 'Response integrity preserved.',
        ], 201);
    });

    $this->getJson('/security-header-test-json')
        ->assertCreated()
        ->assertExactJson([
            'status' => 'success',
            'message' => 'Response integrity preserved.',
        ])
        ->assertHeader('Content-Type', 'application/json')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY');
});
