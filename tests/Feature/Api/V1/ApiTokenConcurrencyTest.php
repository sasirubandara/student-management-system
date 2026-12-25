<?php

use App\Models\User;
use App\Services\ApiTokenService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

it('rejects API token issuance when account security state changes during authentication', function (
    string $scenario
) {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('OriginalPassword123!'),
    ]);

    $originalUser = $user->fresh();

    $stateChanged = false;

    User::retrieved(function (User $retrievedUser) use (
        $user,
        $scenario,
        &$stateChanged
    ): void {
        if (
            $stateChanged ||
            $retrievedUser->getKey() !== $user->getKey()
        ) {
            return;
        }

        $stateChanged = true;

        $query = DB::table('users')
            ->where('id', $user->getKey());

        match ($scenario) {
            'password-changed' => $query->update([
                'password' => Hash::make('UpdatedPassword456!'),
            ]),

            'account-deactivated' => $query->update([
                'is_active' => false,
            ]),

            'unsupported-role' => $query->update([
                'role' => 'visitor',
            ]),

            'email-changed' => $query->update([
                'email' => 'updated-account@example.test',
            ]),

            'authentication-version-advanced' => $query->increment(
                'auth_version'
            ),

            'account-reactivated' => (function () use ($query): void {
                $query->update([
                    'is_active' => false,
                    'auth_version' => DB::raw('auth_version + 1'),
                ]);

                $query->update([
                    'is_active' => true,
                ]);
            })(),

            default => throw new InvalidArgumentException(
                'Unsupported account state scenario.'
            ),
        };
    });

    $this->actingAsGuest('web');

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $originalUser->email,
        'password' => 'OriginalPassword123!',
    ]);

    expect($stateChanged)->toBeTrue();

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

    $currentUser = $user->fresh();

    match ($scenario) {
        'password-changed' => expect(Hash::check(
            'UpdatedPassword456!',
            $currentUser->password
        ))->toBeTrue(),

        'account-deactivated' => expect(
            $currentUser->isActive()
        )->toBeFalse(),

        'unsupported-role' => expect(
            $currentUser->role
        )->toBe('visitor'),

        'email-changed' => expect(
            $currentUser->email
        )->toBe('updated-account@example.test'),

        'authentication-version-advanced' => expect(
            $currentUser->auth_version
        )->toBe($originalUser->auth_version + 1),

        'account-reactivated' => expect(
            $currentUser->isActive()
        )->toBeTrue()
            ->and($currentUser->auth_version)
            ->toBe($originalUser->auth_version + 1),
    };
})->with([
    'password changes during authentication' => [
        'password-changed',
    ],
    'account is deactivated during authentication' => [
        'account-deactivated',
    ],
    'account loses its supported role during authentication' => [
        'unsupported-role',
    ],
    'account email changes during authentication' => [
        'email-changed',
    ],
    'authentication version advances during authentication' => [
        'authentication-version-advanced',
    ],
    'account is deactivated and reactivated during authentication' => [
        'account-reactivated',
    ],
]);

it('rolls back newly created API tokens when token issuance fails after insertion', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('OriginalPassword123!'),
    ]);

    $otherUser = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $existingToken = $user->createToken(
        'existing-api-token',
        ['read'],
        now()->addDays(7)
    );

    $otherUserToken = $otherUser->createToken(
        'unrelated-api-token',
        ['read'],
        now()->addDays(7)
    );

    $originalUser = $user->fresh();

    $originalTokenIds = PersonalAccessToken::query()
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($originalTokenIds)->toHaveCount(2);

    $insertedTokenId = null;
    $tokenCountDuringFailure = null;

    PersonalAccessToken::created(function (
        PersonalAccessToken $token
    ) use (
        $user,
        &$insertedTokenId,
        &$tokenCountDuringFailure
    ): void {
        if (
            $token->tokenable_id !== $user->id ||
            $token->tokenable_type !== $user->getMorphClass() ||
            $token->name !== 'student-management-api'
        ) {
            return;
        }

        $insertedTokenId = $token->getKey();

        $tokenCountDuringFailure = $user->tokens()->count();

        throw new RuntimeException(
            'Simulated API token creation failure.'
        );
    });

    $service = app(ApiTokenService::class);

    expect(function () use ($service, $user): void {
        $service->issue(
            $user->email,
            'OriginalPassword123!'
        );
    })->toThrow(
        RuntimeException::class,
        'Simulated API token creation failure.'
    );

    expect($insertedTokenId)->not->toBeNull();

    expect($tokenCountDuringFailure)->toBe(2);

    $this->assertDatabaseMissing('personal_access_tokens', [
        'id' => $insertedTokenId,
    ]);

    expect(
        PersonalAccessToken::query()
            ->orderBy('id')
            ->pluck('id')
            ->all()
    )->toBe($originalTokenIds);

    expect($user->tokens()->count())->toBe(1);
    expect($otherUser->tokens()->count())->toBe(1);

    $user->refresh();

    expect($user->password)
        ->toBe($originalUser->password);

    expect($user->auth_version)
        ->toBe($originalUser->auth_version);

    expect($user->getRememberToken())
        ->toBe($originalUser->getRememberToken());

    expect($user->isActive())->toBeTrue();

    $this->actingAsGuest('web');

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($existingToken->plainTextToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($otherUserToken->plainTextToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $otherUser->id);
});

it('rejects API token issuance when the account disappears during authentication', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('OriginalPassword123!'),
    ]);

    $accountDeleted = false;

    User::retrieved(function (User $retrievedUser) use (
        $user,
        &$accountDeleted
    ): void {
        if (
            $accountDeleted ||
            $retrievedUser->getKey() !== $user->getKey()
        ) {
            return;
        }

        $accountDeleted = true;

        DB::table('users')
            ->where('id', $user->getKey())
            ->delete();
    });

    $this->actingAsGuest('web');

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ]);

    expect($accountDeleted)->toBeTrue();

    $response->assertUnprocessable()
        ->assertExactJson([
            'message' => 'The provided credentials are invalid.',
            'errors' => [
                'email' => [
                    'The provided credentials are invalid.',
                ],
            ],
        ]);

    $this->assertDatabaseMissing('users', [
        'id' => $user->id,
    ]);

    $this->assertDatabaseCount('personal_access_tokens', 0);
});

it('rejects API token issuance when a supported account role changes during authentication', function (
    string $originalRole,
    string $updatedRole
) {
    $user = User::factory()->create([
        'role' => $originalRole,
        'is_active' => true,
        'password' => Hash::make('OriginalPassword123!'),
    ]);

    $roleChanged = false;

    User::retrieved(function (User $retrievedUser) use (
        $user,
        $updatedRole,
        &$roleChanged
    ): void {
        if (
            $roleChanged ||
            $retrievedUser->getKey() !== $user->getKey()
        ) {
            return;
        }

        $roleChanged = true;

        DB::table('users')
            ->where('id', $user->getKey())
            ->update([
                'role' => $updatedRole,
            ]);
    });

    $this->actingAsGuest('web');

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ]);

    expect($roleChanged)->toBeTrue();

    $response->assertUnprocessable()
        ->assertExactJson([
            'message' => 'The provided credentials are invalid.',
            'errors' => [
                'email' => [
                    'The provided credentials are invalid.',
                ],
            ],
        ]);

    expect($user->fresh()->role)->toBe($updatedRole);

    expect($user->tokens()->count())->toBe(0);

    $this->assertDatabaseCount('personal_access_tokens', 0);

    $retryResponse = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ]);

    $retryResponse->assertCreated()
        ->assertJsonPath('token_type', 'Bearer');

    expect($user->tokens()->count())->toBe(1);

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($retryResponse->json('access_token'))
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.role', $updatedRole);
})->with([
    'staff promoted to administrator' => [
        User::ROLE_STAFF,
        User::ROLE_ADMIN,
    ],
    'administrator demoted to staff' => [
        User::ROLE_ADMIN,
        User::ROLE_STAFF,
    ],
]);
