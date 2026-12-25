<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->actingAsGuest('web');
});

function assertPrivateApiResponse(TestResponse $response): void
{
    $response->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->headers->hasCacheControlDirective('private'))->toBeTrue();
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    expect($response->headers->hasCacheControlDirective('public'))->toBeFalse();
    expect($response->headers->hasCacheControlDirective('s-maxage'))->toBeFalse();
}

it('prevents storage of the one-time bearer token response', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('SyntheticPassword123!'),
    ]);

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'SyntheticPassword123!',
    ])->assertCreated()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonStructure(['access_token', 'expires_at'])
        ->assertHeader('X-RateLimit-Remaining', '4');

    assertPrivateApiResponse($response);
});

it('prevents storage of successful protected API responses', function (string $method, string $path) {
    $user = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $token = $user->createToken('cache-check', ['read'], now()->addDay());

    $response = $this->withToken($token->plainTextToken)
        ->json($method, '/api/v1/'.$path)
        ->assertOk();

    if ($method === 'POST') {
        $response->assertJsonPath('message', 'API token revoked successfully.');
        expect($user->tokens()->count())->toBe(0);
    } else {
        $response->assertJsonStructure(['data']);
    }

    assertPrivateApiResponse($response);
})->with([
    'account' => ['GET', 'auth/me'],
    'logout' => ['POST', 'auth/logout'],
    'students' => ['GET', 'students'],
    'teachers' => ['GET', 'teachers'],
    'classes' => ['GET', 'academic-classes'],
    'subjects' => ['GET', 'subjects'],
]);

it('prevents storage of API errors even without a matched route or JSON Accept header', function (
    string $method,
    string $path,
    int $status
) {
    $response = $this->call($method, '/api/v1/'.$path)
        ->assertStatus($status)
        ->assertJsonStructure(['message']);

    assertPrivateApiResponse($response);
})->with([
    'missing credentials' => ['GET', 'auth/me', 401],
    'unknown path' => ['GET', 'missing-directory', 404],
    'unsupported method' => ['POST', 'students', 405],
    'invalid input' => ['POST', 'auth/token', 422],
]);

it('prevents storage of rejected directory requests', function (
    bool $active,
    array $abilities,
    string $query,
    int $status
) {
    $user = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => $active]);
    $token = $user->createToken('cache-check', $abilities, now()->addDay());

    $response = $this->withToken($token->plainTextToken)
        ->getJson('/api/v1/students'.$query)
        ->assertStatus($status)
        ->assertJsonMissingPath('data');

    assertPrivateApiResponse($response);
})->with([
    'inactive account' => [false, ['read'], '', 403],
    'missing ability' => [true, [], '', 403],
    'invalid pagination' => [true, ['read'], '?per_page=101', 422],
]);

it('preserves retry headers while preventing storage of throttled token responses', function () {
    $this->freezeSecond();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [])->assertUnprocessable();
    }

    $response = $this->postJson('/api/v1/auth/token', [])
        ->assertStatus(429)
        ->assertHeader('Retry-After', '60')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertJsonMissingPath('access_token');

    assertPrivateApiResponse($response);
});

it('prevents storage of rendered API server errors', function () {
    Route::get('/api/v1/cache-error-probe', fn () => abort(500));

    $response = $this->getJson('/api/v1/cache-error-probe')->assertStatus(500);

    assertPrivateApiResponse($response);
});

it('overrides conflicting public cache instructions on API responses', function () {
    Route::get('/api/v1/cache-policy-probe', fn () => response()->json(
        ['data' => []],
        200,
        ['Cache-Control' => 'public, max-age=600, s-maxage=900, immutable']
    ));

    $response = $this->getJson('/api/v1/cache-policy-probe')
        ->assertOk()
        ->assertExactJson(['data' => []]);

    assertPrivateApiResponse($response);
    expect($response->headers->hasCacheControlDirective('max-age'))->toBeFalse();
    expect($response->headers->hasCacheControlDirective('immutable'))->toBeFalse();
});
