<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

it('rejects malformed API token credentials without issuing tokens', function (
    array $overrides,
    string $errorField
) {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
        ...$overrides,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$errorField])
        ->assertJsonMissingPath('access_token')
        ->assertJsonMissingPath('token_type')
        ->assertJsonMissingPath('expires_at');

    expect($user->tokens()->count())->toBe(0);

    $this->assertDatabaseCount('personal_access_tokens', 0);
})->with([
    'null email' => [
        ['email' => null],
        'email',
    ],
    'empty email' => [
        ['email' => ''],
        'email',
    ],
    'whitespace email' => [
        ['email' => '   '],
        'email',
    ],
    'invalid email format' => [
        ['email' => 'invalid-email'],
        'email',
    ],
    'array email' => [
        ['email' => ['staff@example.test']],
        'email',
    ],
    'associative array email' => [
        ['email' => ['value' => 'staff@example.test']],
        'email',
    ],
    'integer email' => [
        ['email' => 12345],
        'email',
    ],
    'boolean email' => [
        ['email' => true],
        'email',
    ],
    'oversized email' => [
        ['email' => str_repeat('a', 256).'@example.test'],
        'email',
    ],
    'null password' => [
        ['password' => null],
        'password',
    ],
    'empty password' => [
        ['password' => ''],
        'password',
    ],
    'whitespace password' => [
        ['password' => '   '],
        'password',
    ],
    'array password' => [
        ['password' => ['TestPassword123!']],
        'password',
    ],
    'associative array password' => [
        ['password' => ['value' => 'TestPassword123!']],
        'password',
    ],
    'integer password' => [
        ['password' => 123456],
        'password',
    ],
    'boolean password' => [
        ['password' => true],
        'password',
    ],
    'oversized password' => [
        ['password' => str_repeat('A', 4097)],
        'password',
    ],
]);

it('returns generic credential errors without disclosing account eligibility', function (
    string $scenario
) {
    $user = User::factory()->create([
        'role' => $scenario === 'unsupported-role'
            ? 'visitor'
            : User::ROLE_STAFF,
        'is_active' => $scenario !== 'inactive',
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $scenario === 'unknown-email'
            ? 'unknown-account@example.test'
            : $user->email,
        'password' => $scenario === 'incorrect-password'
            ? 'IncorrectPassword123!'
            : 'TestPassword123!',
    ]);

    $response->assertUnprocessable()
        ->assertExactJson([
            'message' => 'The provided credentials are invalid.',
            'errors' => [
                'email' => [
                    'The provided credentials are invalid.',
                ],
            ],
        ]);

    expect($user->tokens()->count())->toBe(0);

    $this->assertDatabaseCount('personal_access_tokens', 0);
})->with([
    'unknown email address' => ['unknown-email'],
    'incorrect password' => ['incorrect-password'],
    'inactive account' => ['inactive'],
    'unsupported account role' => ['unsupported-role'],
]);

it('preserves existing API tokens when credential verification fails', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $existingToken = $user->createToken(
        'existing-api-token',
        ['read'],
        now()->addDays(7)
    );

    $originalTokenId = $existingToken->accessToken->id;

    $this->actingAsGuest('web');

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'IncorrectPassword123!',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email'])
        ->assertJsonMissingPath('access_token');

    expect($user->tokens()->count())->toBe(1);

    $this->assertDatabaseHas('personal_access_tokens', [
        'id' => $originalTokenId,
        'tokenable_id' => $user->id,
        'tokenable_type' => $user->getMorphClass(),
    ]);

    $this->withToken($existingToken->plainTextToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
});

it('allows password input at the maximum validation length to reach credential verification', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => str_repeat('A', 4096),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email'])
        ->assertJsonMissingValidationErrors(['password'])
        ->assertJsonPath(
            'errors.email.0',
            'The provided credentials are invalid.'
        )
        ->assertJsonMissingPath('access_token');

    expect($user->tokens()->count())->toBe(0);
});

it('issues API tokens with the exact approved response contract', function (
    string $role
) {
    $this->freezeSecond();

    $user = User::factory()->create([
        'role' => $role,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ]);

    $response->assertCreated();

    $plainTextToken = $response->json('access_token');

    expect($plainTextToken)
        ->toBeString()
        ->not->toBeEmpty();

    $response->assertExactJson([
        'message' => 'API token issued successfully.',
        'token_type' => 'Bearer',
        'access_token' => $plainTextToken,
        'expires_at' => now()->addDays(7)->toIso8601String(),
    ]);

    expect($user->tokens()->count())->toBe(1);

    $token = PersonalAccessToken::findToken($plainTextToken);

    expect($token)->toBeInstanceOf(PersonalAccessToken::class);

    expect($token->tokenable_id)->toBe($user->id);
    expect($token->tokenable_type)->toBe($user->getMorphClass());
    expect($token->name)->toBe('student-management-api');
    expect($token->abilities)->toBe(['read']);

    expect($token->expires_at->equalTo(now()->addDays(7)))
        ->toBeTrue();

    expect($token->last_used_at)->toBeNull();
})->with([
    'active administrator' => [User::ROLE_ADMIN],
    'active staff member' => [User::ROLE_STAFF],
]);

it('ignores client supplied API token configuration and ownership attributes', function () {
    $this->freezeSecond();

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $this->actingAsGuest('web');

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $staff->email,
        'password' => 'TestPassword123!',
        'name' => 'custom-token',
        'token_name' => 'custom-token',
        'abilities' => ['*', 'write', 'delete', 'admin'],
        'expires_at' => now()->addYears(10)->toIso8601String(),
        'tokenable_id' => $admin->id,
        'tokenable_type' => $admin->getMorphClass(),
        'user_id' => $admin->id,
        'role' => User::ROLE_ADMIN,
        'is_active' => false,
    ]);

    $response->assertCreated()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath(
            'expires_at',
            now()->addDays(7)->toIso8601String()
        );

    $plainTextToken = $response->json('access_token');

    $token = PersonalAccessToken::findToken($plainTextToken);

    expect($token)->toBeInstanceOf(PersonalAccessToken::class);

    expect($token->name)->toBe('student-management-api');
    expect($token->abilities)->toBe(['read']);
    expect($token->tokenable_id)->toBe($staff->id);
    expect($token->tokenable_type)->toBe($staff->getMorphClass());

    expect($token->expires_at->equalTo(now()->addDays(7)))
        ->toBeTrue();

    expect($staff->tokens()->count())->toBe(1);
    expect($admin->tokens()->count())->toBe(0);

    expect($staff->fresh()->role)->toBe(User::ROLE_STAFF);
    expect($staff->fresh()->isActive())->toBeTrue();

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($plainTextToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $staff->id)
        ->assertJsonPath('data.role', User::ROLE_STAFF);
});

it('stores only the hashed API token secret in the database', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ]);

    $response->assertCreated();

    $plainTextToken = $response->json('access_token');

    expect($plainTextToken)
        ->toBeString()
        ->not->toBeEmpty();

    $token = $user->tokens()->sole();

    $parts = explode('|', $plainTextToken, 2);

    expect($parts)->toHaveCount(2);

    [$tokenId, $tokenSecret] = $parts;

    expect($tokenId)->toBe((string) $token->id);
    expect($tokenSecret)->not->toBeEmpty();

    expect($token->token)
        ->toBe(hash('sha256', $tokenSecret));

    expect($token->token)->not->toBe($plainTextToken);
    expect($token->token)->not->toBe($tokenSecret);

    $this->assertDatabaseMissing('personal_access_tokens', [
        'token' => $plainTextToken,
    ]);

    $this->assertDatabaseMissing('personal_access_tokens', [
        'token' => $tokenSecret,
    ]);

    expect(PersonalAccessToken::findToken($plainTextToken)?->id)
        ->toBe($token->id);
});

it('issues independent API tokens without invalidating existing credentials', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $credentials = [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ];

    $this->actingAsGuest('web');

    $firstResponse = $this->postJson(
        '/api/v1/auth/token',
        $credentials
    )->assertCreated();

    $firstToken = $firstResponse->json('access_token');

    expect($user->tokens()->count())->toBe(1);

    $secondResponse = $this->postJson(
        '/api/v1/auth/token',
        $credentials
    )->assertCreated();

    $secondToken = $secondResponse->json('access_token');

    expect($firstToken)->toBeString()->not->toBeEmpty();
    expect($secondToken)->toBeString()->not->toBeEmpty();

    expect($firstToken)->not->toBe($secondToken);

    expect($user->tokens()->count())->toBe(2);

    $firstRecord = PersonalAccessToken::findToken($firstToken);
    $secondRecord = PersonalAccessToken::findToken($secondToken);

    expect($firstRecord)->toBeInstanceOf(PersonalAccessToken::class);
    expect($secondRecord)->toBeInstanceOf(PersonalAccessToken::class);

    expect($firstRecord->id)->not->toBe($secondRecord->id);
    expect($firstRecord->token)->not->toBe($secondRecord->token);

    expect($firstRecord->abilities)->toBe(['read']);
    expect($secondRecord->abilities)->toBe(['read']);

    foreach ([$firstToken, $secondToken] as $token) {
        Auth::guard('sanctum')->forgetUser();

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    }
});

it('does not expose issued API credentials through authenticated account responses', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ]);

    $response->assertCreated();

    $plainTextToken = $response->json('access_token');

    $token = $user->tokens()->sole();

    Auth::guard('sanctum')->forgetUser();

    $accountResponse = $this->withToken($plainTextToken)
        ->getJson('/api/v1/auth/me');

    $accountResponse->assertOk()
        ->assertExactJson([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ],
        ]);

    $content = $accountResponse->getContent();

    expect($content)->not->toContain($plainTextToken);
    expect($content)->not->toContain($token->token);
    expect($content)->not->toContain($user->password);
    expect($content)->not->toContain('TestPassword123!');
});
