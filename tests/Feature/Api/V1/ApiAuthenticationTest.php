<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

function issueApiTestToken(
    User $user,
    ?DateTimeInterface $expiresAt = null
): string {
    return $user->createToken(
        'automated-api-test',
        ['read'],
        $expiresAt ?? now()->addDays(7)
    )->plainTextToken;
}

it('issues a token for valid credentials belonging to an active user', function () {
    $user = User::factory()->create([
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest();

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ]);

    $response->assertCreated()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonStructure([
            'message',
            'token_type',
            'access_token',
            'expires_at',
        ]);

    $plainTextToken = $response->json('access_token');

    expect($plainTextToken)->toBeString()->not->toBeEmpty();

    expect($user->tokens()->count())->toBe(1);

    $this->assertDatabaseHas('personal_access_tokens', [
        'tokenable_type' => $user->getMorphClass(),
        'tokenable_id' => $user->id,
        'name' => 'student-management-api',
    ]);

    expect($user->tokens()->first()->token)
        ->not->toBe($plainTextToken);
});

it('rejects incorrect credentials without creating a token', function () {
    $user = User::factory()->create([
        'password' => Hash::make('CorrectPassword123!'),
    ]);

    $this->actingAsGuest();

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'IncorrectPassword123!',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    expect($user->tokens()->count())->toBe(0);
});

it('rejects inactive accounts without disclosing their status', function () {
    $user = User::factory()->create([
        'is_active' => false,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest();

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    expect($user->tokens()->count())->toBe(0);
});

it('validates the required token request fields', function () {
    $this->actingAsGuest();

    $this->postJson('/api/v1/auth/token', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password']);
});

it('rejects unauthenticated requests to protected API endpoints', function () {
    $this->actingAsGuest();

    $this->getJson('/api/v1/auth/me')
        ->assertUnauthorized();

    $this->postJson('/api/v1/auth/logout')
        ->assertUnauthorized();
});

it('does not accept a web session as API token authentication', function () {
    // The global Pest setup already authenticates a web user.
    $this->getJson('/api/v1/auth/me')
        ->assertUnauthorized();
});

it('returns only approved attributes for authenticated users', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $token = issueApiTestToken($user);

    $this->actingAsGuest();

    $this->withToken($token)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ],
        ]);
});

it('rejects invalid bearer tokens', function () {
    $this->actingAsGuest();

    $this->withToken('invalid-test-token')
        ->getJson('/api/v1/auth/me')
        ->assertUnauthorized();
});

it('rejects expired bearer tokens', function () {
    $user = User::factory()->create();

    $token = issueApiTestToken(
        $user,
        now()->subMinute()
    );

    $this->actingAsGuest();

    $this->withToken($token)
        ->getJson('/api/v1/auth/me')
        ->assertUnauthorized();
});

it('denies API access after an account becomes inactive', function () {
    $user = User::factory()->create();

    $token = issueApiTestToken($user);

    $user->update(['is_active' => false]);

    $this->actingAsGuest();

    $this->withToken($token)
        ->getJson('/api/v1/auth/me')
        ->assertForbidden()
        ->assertJsonPath(
            'message',
            'This account is inactive or unauthorized.'
        );
});

it('revokes the current token without deleting other tokens', function () {
    $user = User::factory()->create();

    $currentToken = issueApiTestToken($user);
    $otherToken = issueApiTestToken($user);

    $this->actingAsGuest();

    $this->withToken($currentToken)
        ->postJson('/api/v1/auth/logout')
        ->assertOk()
        ->assertJsonPath(
            'message',
            'API token revoked successfully.'
        );

    expect($user->tokens()->count())->toBe(1);

    // Simulate a new request's authentication state.
    Auth::guard('sanctum')->forgetUser();

    $this->withToken($currentToken)
        ->getJson('/api/v1/auth/me')
        ->assertUnauthorized();

    // Clear the cached identity before testing another token.
    Auth::guard('sanctum')->forgetUser();

    $this->withToken($otherToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
});

it('rate limits repeated token requests', function () {
    $this->actingAsGuest();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [
            'email' => 'unknown@example.test',
            'password' => 'InvalidPassword123!',
        ])->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/token', [
        'email' => 'unknown@example.test',
        'password' => 'InvalidPassword123!',
    ])->assertStatus(429);
});

it('does not issue API tokens to unsupported user roles', function () {
    $user = User::factory()->create([
        'role' => 'visitor',
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest();

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    expect($user->tokens()->count())->toBe(0);
});

it('rejects existing API tokens after a user loses an authorized role', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $token = issueApiTestToken($user);

    $user->update([
        'role' => 'visitor',
    ]);

    $this->actingAsGuest();

    $this->withToken($token)
        ->getJson('/api/v1/auth/me')
        ->assertForbidden()
        ->assertJsonPath(
            'message',
            'This account is inactive or unauthorized.'
        );
});
