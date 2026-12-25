<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

it('rejects valid API credentials after the authentication request limit is exhausted', function () {
    $this->freezeSecond();

    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'IncorrectPassword123!',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    expect($user->tokens()->count())->toBe(0);

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ])
        ->assertStatus(429)
        ->assertHeader('Retry-After', '60')
        ->assertHeader('X-RateLimit-Limit', '5')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertJsonMissingPath('access_token')
        ->assertJsonMissingPath('token_type')
        ->assertJsonMissingPath('expires_at');

    expect($user->tokens()->count())->toBe(0);

    $this->assertDatabaseCount('personal_access_tokens', 0);
});

it('restores API authentication after the rate limit window expires', function () {
    $this->freezeSecond();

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

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'IncorrectPassword123!',
        ])->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/token', $credentials)
        ->assertStatus(429)
        ->assertHeader('Retry-After', '60');

    $this->travel(59)->seconds();

    $this->postJson('/api/v1/auth/token', $credentials)
        ->assertStatus(429)
        ->assertHeader('Retry-After', '1');

    expect($user->tokens()->count())->toBe(0);

    $this->travel(1)->second();

    $response = $this->postJson(
        '/api/v1/auth/token',
        $credentials
    );

    $response->assertCreated()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertHeader('X-RateLimit-Limit', '5')
        ->assertHeader('X-RateLimit-Remaining', '4');

    expect($user->tokens()->count())->toBe(1);

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($response->json('access_token'))
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
});

it('isolates API authentication rate limits between independent client IP addresses', function () {
    $this->freezeSecond();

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

    $this->withServerVariables([
        'REMOTE_ADDR' => '192.0.2.10',
    ]);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'IncorrectPassword123!',
        ])->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/token', $credentials)
        ->assertStatus(429);

    expect($user->tokens()->count())->toBe(0);

    $this->withServerVariables([
        'REMOTE_ADDR' => '192.0.2.20',
    ]);

    $this->postJson('/api/v1/auth/token', $credentials)
        ->assertCreated()
        ->assertHeader('X-RateLimit-Remaining', '4');

    expect($user->tokens()->count())->toBe(1);

    $this->withServerVariables([
        'REMOTE_ADDR' => '192.0.2.10',
    ]);

    $this->postJson('/api/v1/auth/token', $credentials)
        ->assertStatus(429);

    expect($user->tokens()->count())->toBe(1);
});

it('preserves existing API tokens when authentication requests are throttled', function () {
    $this->freezeSecond();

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

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'IncorrectPassword123!',
        ])->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ])->assertStatus(429);

    expect($user->tokens()->count())->toBe(1);

    $this->assertDatabaseHas('personal_access_tokens', [
        'id' => $originalTokenId,
        'tokenable_id' => $user->id,
        'tokenable_type' => $user->getMorphClass(),
    ]);

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($existingToken->plainTextToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
});

it('counts successful API token issuance requests towards the authentication rate limit', function () {
    $this->freezeSecond();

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

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', $credentials)
            ->assertCreated()
            ->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader(
                'X-RateLimit-Remaining',
                (string) (5 - $attempt)
            );

        expect($user->tokens()->count())->toBe($attempt);
    }

    $this->postJson('/api/v1/auth/token', $credentials)
        ->assertStatus(429)
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertJsonMissingPath('access_token');

    expect($user->tokens()->count())->toBe(5);

    $this->assertDatabaseCount('personal_access_tokens', 5);
});

it('counts malformed API token requests towards the authentication rate limit', function () {
    $this->freezeSecond();

    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $invalidRequests = [
        [],
        [
            'email' => 'invalid-email',
            'password' => 'TestPassword123!',
        ],
        [
            'email' => ['staff@example.test'],
            'password' => 'TestPassword123!',
        ],
        [
            'email' => $user->email,
            'password' => ['invalid-password'],
        ],
        [
            'email' => $user->email,
            'password' => str_repeat('A', 4097),
        ],
    ];

    foreach ($invalidRequests as $payload) {
        $this->postJson('/api/v1/auth/token', $payload)
            ->assertUnprocessable()
            ->assertJsonMissingPath('access_token');
    }

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ])
        ->assertStatus(429)
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertJsonMissingPath('access_token');

    expect($user->tokens()->count())->toBe(0);

    $this->assertDatabaseCount('personal_access_tokens', 0);
});

it('shares the API authentication request limit across different account identities from the same IP', function () {
    $this->freezeSecond();

    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $this->withServerVariables([
        'REMOTE_ADDR' => '192.0.2.30',
    ]);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [
            'email' => "unknown{$attempt}@example.test",
            'password' => 'IncorrectPassword123!',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ])
        ->assertStatus(429)
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertJsonMissingPath('access_token');

    expect($user->tokens()->count())->toBe(0);

    $this->assertDatabaseCount('personal_access_tokens', 0);
});

it('limits sustained API authentication requests for the same account and IP', function () {
    $this->freezeSecond();

    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $this->withServerVariables([
        'REMOTE_ADDR' => '192.0.2.40',
    ]);

    $invalidCredentials = [
        'email' => $user->email,
        'password' => 'IncorrectPassword123!',
    ];

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', $invalidCredentials)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    $this->travel(61)->seconds();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', $invalidCredentials)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    $this->travel(61)->seconds();

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '10')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertJsonMissingPath('access_token');

    expect($user->tokens()->count())->toBe(0);

    $this->assertDatabaseCount('personal_access_tokens', 0);
});

it('normalizes email identifiers for sustained API authentication rate limiting', function () {
    $this->freezeSecond();

    $user = User::factory()->create([
        'email' => 'rate-limit@example.test',
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $this->withServerVariables([
        'REMOTE_ADDR' => '192.0.2.50',
    ]);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [
            'email' => 'rate-limit@example.test',
            'password' => 'IncorrectPassword123!',
        ])->assertUnprocessable();
    }

    $this->travel(61)->seconds();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [
            'email' => 'RATE-LIMIT@EXAMPLE.TEST',
            'password' => 'IncorrectPassword123!',
        ])->assertUnprocessable();
    }

    $this->travel(61)->seconds();

    $this->postJson('/api/v1/auth/token', [
        'email' => 'rate-limit@example.test',
        'password' => 'TestPassword123!',
    ])
        ->assertStatus(429)
        ->assertJsonMissingPath('access_token');

    expect($user->tokens()->count())->toBe(0);
});

it('isolates sustained API authentication limits between different accounts using the same IP', function () {
    $this->freezeSecond();

    $firstUser = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('FirstPassword123!'),
    ]);

    $secondUser = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('SecondPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $this->withServerVariables([
        'REMOTE_ADDR' => '192.0.2.60',
    ]);

    for ($window = 1; $window <= 2; $window++) {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/v1/auth/token', [
                'email' => $firstUser->email,
                'password' => 'IncorrectPassword123!',
            ])->assertUnprocessable();
        }

        $this->travel(61)->seconds();
    }

    $this->postJson('/api/v1/auth/token', [
        'email' => $firstUser->email,
        'password' => 'FirstPassword123!',
    ])->assertStatus(429);

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $secondUser->email,
        'password' => 'SecondPassword123!',
    ]);

    $response->assertCreated()
        ->assertJsonPath('token_type', 'Bearer');

    expect($firstUser->tokens()->count())->toBe(0);
    expect($secondUser->tokens()->count())->toBe(1);

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($response->json('access_token'))
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $secondUser->id);
});

it('restores API authentication after the sustained account rate limit expires', function () {
    $this->freezeSecond();

    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $this->actingAsGuest('web');

    $this->withServerVariables([
        'REMOTE_ADDR' => '192.0.2.70',
    ]);

    $credentials = [
        'email' => $user->email,
        'password' => 'TestPassword123!',
    ];

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'IncorrectPassword123!',
        ])->assertUnprocessable();
    }

    $this->travel(61)->seconds();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'IncorrectPassword123!',
        ])->assertUnprocessable();
    }

    $this->travel(538)->seconds();

    $this->postJson('/api/v1/auth/token', $credentials)
        ->assertStatus(429)
        ->assertHeader('Retry-After', '1');

    expect($user->tokens()->count())->toBe(0);

    $this->travel(1)->second();

    $response = $this->postJson(
        '/api/v1/auth/token',
        $credentials
    );

    $response->assertCreated()
        ->assertJsonPath('token_type', 'Bearer');

    expect($user->tokens()->count())->toBe(1);

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($response->json('access_token'))
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
});
