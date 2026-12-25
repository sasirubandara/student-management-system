<?php

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SessionLifecycleService;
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

function assertApiTestTokenRemainsValid(
    User $user,
    string $plainTextToken
): void {
    test()->actingAsGuest('web');

    Auth::guard('sanctum')->forgetUser();

    test()->withToken($plainTextToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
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

it('revokes all API tokens belonging to a user after a successful password change', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('OriginalPassword123!'),
    ]);

    $otherUser = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $firstToken = issueApiTestToken($user);
    $secondToken = issueApiTestToken($user);
    $otherUserToken = issueApiTestToken($otherUser);

    expect($user->tokens()->count())->toBe(2);
    expect($otherUser->tokens()->count())->toBe(1);

    $this->actingAs($user, 'web')
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas(
            'password_success',
            'Your password has been updated successfully.'
        );

    expect(Hash::check(
        'UpdatedPassword456!',
        $user->fresh()->password
    ))->toBeTrue();

    $this->assertAuthenticatedAs($user, 'web');

    expect($user->tokens()->count())->toBe(0);
    expect($otherUser->tokens()->count())->toBe(1);

    $this->actingAsGuest('web');

    foreach ([$firstToken, $secondToken] as $token) {
        Auth::guard('sanctum')->forgetUser();

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($otherUserToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $otherUser->id);
});

it('revokes all API tokens when an account is deactivated', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $firstToken = issueApiTestToken($staff);
    $secondToken = issueApiTestToken($staff);

    expect($staff->tokens()->count())->toBe(2);

    $this->actingAs($admin, 'web')
        ->patch(route('users.status.update', $staff), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect($staff->fresh()->is_active)->toBeFalse();
    expect($staff->tokens()->count())->toBe(0);

    $this->actingAsGuest('web');

    foreach ([$firstToken, $secondToken] as $token) {
        Auth::guard('sanctum')->forgetUser();

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }
});

it('does not restore revoked API tokens when an account is reactivated', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $firstToken = issueApiTestToken($staff);
    $secondToken = issueApiTestToken($staff);

    expect($staff->tokens()->count())->toBe(2);

    $this->actingAs($admin, 'web')
        ->patch(route('users.status.update', $staff), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect($staff->fresh()->is_active)->toBeFalse();
    expect($staff->tokens()->count())->toBe(0);

    $this->actingAs($admin, 'web')
        ->patch(route('users.status.update', $staff), [
            'is_active' => 1,
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect($staff->fresh()->is_active)->toBeTrue();
    expect($staff->tokens()->count())->toBe(0);

    $this->actingAsGuest('web');

    foreach ([$firstToken, $secondToken] as $token) {
        Auth::guard('sanctum')->forgetUser();

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    Auth::guard('sanctum')->forgetUser();

    $this->withoutToken();

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $staff->email,
        'password' => 'TestPassword123!',
    ]);

    $response->assertCreated()
        ->assertJsonPath('token_type', 'Bearer');

    $newToken = $response->json('access_token');

    expect($newToken)->toBeString()->not->toBeEmpty();
    expect($staff->tokens()->count())->toBe(1);

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($newToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $staff->id);
});

it('preserves unrelated API tokens during account deactivation', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $otherStaff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $staffToken = issueApiTestToken($staff);
    $adminToken = issueApiTestToken($admin);
    $otherStaffToken = issueApiTestToken($otherStaff);

    expect($staff->tokens()->count())->toBe(1);
    expect($admin->tokens()->count())->toBe(1);
    expect($otherStaff->tokens()->count())->toBe(1);

    $this->actingAs($admin, 'web')
        ->patch(route('users.status.update', $staff), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect($staff->fresh()->is_active)->toBeFalse();

    expect($staff->tokens()->count())->toBe(0);
    expect($admin->tokens()->count())->toBe(1);
    expect($otherStaff->tokens()->count())->toBe(1);

    $this->actingAsGuest('web');

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($staffToken)
        ->getJson('/api/v1/auth/me')
        ->assertUnauthorized();

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($adminToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $admin->id);

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($otherStaffToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $otherStaff->id);
});

it('preserves API tokens when an active account status remains unchanged', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $firstToken = issueApiTestToken($staff);
    $secondToken = issueApiTestToken($staff);

    $originalTokenIds = $staff->tokens()
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($originalTokenIds)->toHaveCount(2);

    $this->actingAs($admin, 'web')
        ->patch(route('users.status.update', $staff), [
            'is_active' => 1,
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect($staff->fresh()->is_active)->toBeTrue();

    expect(
        $staff->tokens()
            ->orderBy('id')
            ->pluck('id')
            ->all()
    )->toBe($originalTokenIds);

    $this->actingAsGuest('web');

    foreach ([$firstToken, $secondToken] as $token) {
        Auth::guard('sanctum')->forgetUser();

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $staff->id);
    }
});

it('preserves API tokens when a password change is rejected', function (
    array $overrides,
    string $errorField
) {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('OriginalPassword123!'),
    ]);

    $firstToken = issueApiTestToken($user);
    $secondToken = issueApiTestToken($user);

    $originalUser = $user->fresh();

    $originalTokenIds = $user->tokens()
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($originalTokenIds)->toHaveCount(2);

    $this->actingAs($user, 'web')
        ->from(route('profile.edit'))
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
            ...$overrides,
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasErrorsIn(
            'updatePassword',
            [$errorField]
        );

    $user->refresh();

    expect($user->password)
        ->toBe($originalUser->password);

    expect($user->getRememberToken())
        ->toBe($originalUser->getRememberToken());

    expect($user->auth_version)
        ->toBe($originalUser->auth_version);

    expect(
        $user->tokens()
            ->orderBy('id')
            ->pluck('id')
            ->all()
    )->toBe($originalTokenIds);

    assertApiTestTokenRemainsValid($user, $firstToken);
    assertApiTestTokenRemainsValid($user, $secondToken);
})->with([
    'incorrect current password' => [
        [
            'current_password' => 'IncorrectPassword123!',
        ],
        'current_password',
    ],
    'password confirmation mismatch' => [
        [
            'password_confirmation' => 'DifferentPassword789!',
        ],
        'password',
    ],
    'reusing the current password' => [
        [
            'password' => 'OriginalPassword123!',
            'password_confirmation' => 'OriginalPassword123!',
        ],
        'password',
    ],
]);

it('preserves API tokens when an unauthorized account deactivation is rejected', function () {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $target = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $staffToken = issueApiTestToken($staff);
    $targetToken = issueApiTestToken($target);

    $originalTarget = $target->fresh();

    $this->actingAs($staff, 'web')
        ->patch(route('users.status.update', $target), [
            'is_active' => 0,
        ])
        ->assertForbidden();

    $target->refresh();

    expect($target->isActive())->toBeTrue();

    expect($target->auth_version)
        ->toBe($originalTarget->auth_version);

    expect($target->getRememberToken())
        ->toBe($originalTarget->getRememberToken());

    expect($target->tokens()->count())->toBe(1);
    expect($staff->tokens()->count())->toBe(1);

    assertApiTestTokenRemainsValid($target, $targetToken);
    assertApiTestTokenRemainsValid($staff, $staffToken);
});

it('preserves API tokens when administrator self-deactivation is rejected', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $firstToken = issueApiTestToken($admin);
    $secondToken = issueApiTestToken($admin);

    $originalAdmin = $admin->fresh();

    $this->actingAs($admin, 'web')
        ->from(route('users.index'))
        ->patch(route('users.status.update', $admin), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasErrors(['is_active']);

    $admin->refresh();

    expect($admin->isActive())->toBeTrue();

    expect($admin->auth_version)
        ->toBe($originalAdmin->auth_version);

    expect($admin->getRememberToken())
        ->toBe($originalAdmin->getRememberToken());

    expect($admin->tokens()->count())->toBe(2);

    assertApiTestTokenRemainsValid($admin, $firstToken);
    assertApiTestTokenRemainsValid($admin, $secondToken);
});

it('rolls back API token revocation when account deactivation audit logging fails', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $firstToken = issueApiTestToken($staff);
    $secondToken = issueApiTestToken($staff);
    $adminToken = issueApiTestToken($admin);

    $originalStaff = $staff->fresh();

    $originalTokenIds = $staff->tokens()
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($originalTokenIds)->toHaveCount(2);

    $tokenCountDuringFailure = null;

    $this->mock(AuditLogger::class, function ($mock) use (
        $staff,
        &$tokenCountDuringFailure
    ): void {
        $mock->shouldReceive('record')
            ->once()
            ->andReturnUsing(function () use (
                $staff,
                &$tokenCountDuringFailure
            ): void {
                $tokenCountDuringFailure = $staff->tokens()->count();

                throw new RuntimeException(
                    'Simulated audit logging failure.'
                );
            });
    });

    $this->actingAs($admin, 'web')
        ->patch(route('users.status.update', $staff), [
            'is_active' => 0,
        ])
        ->assertStatus(500);

    expect($tokenCountDuringFailure)->toBe(0);

    $staff->refresh();

    expect($staff->isActive())->toBeTrue();

    expect($staff->auth_version)
        ->toBe($originalStaff->auth_version);

    expect($staff->getRememberToken())
        ->toBe($originalStaff->getRememberToken());

    expect(
        $staff->tokens()
            ->orderBy('id')
            ->pluck('id')
            ->all()
    )->toBe($originalTokenIds);

    expect($admin->tokens()->count())->toBe(1);

    assertApiTestTokenRemainsValid($staff, $firstToken);
    assertApiTestTokenRemainsValid($staff, $secondToken);
    assertApiTestTokenRemainsValid($admin, $adminToken);
});

it('rolls back API token revocation when password change session revocation fails', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('OriginalPassword123!'),
    ]);

    $otherUser = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $firstToken = issueApiTestToken($user);
    $secondToken = issueApiTestToken($user);
    $otherUserToken = issueApiTestToken($otherUser);

    $originalUser = $user->fresh();

    $originalTokenIds = $user->tokens()
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($originalTokenIds)->toHaveCount(2);

    $tokenCountDuringFailure = null;

    $lifecycleService = $this->partialMock(
        SessionLifecycleService::class
    );

    $lifecycleService
        ->shouldReceive('revokeDatabaseSessions')
        ->once()
        ->andReturnUsing(function () use (
            $user,
            &$tokenCountDuringFailure
        ): void {
            $tokenCountDuringFailure = $user->tokens()->count();

            throw new RuntimeException(
                'Simulated session revocation failure.'
            );
        });

    $this->actingAs($user, 'web')
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertStatus(500);

    expect($tokenCountDuringFailure)->toBe(0);

    $user->refresh();

    expect($user->password)
        ->toBe($originalUser->password);

    expect($user->auth_version)
        ->toBe($originalUser->auth_version);

    expect($user->getRememberToken())
        ->toBe($originalUser->getRememberToken());

    expect(Hash::check(
        'OriginalPassword123!',
        $user->password
    ))->toBeTrue();

    expect(Hash::check(
        'UpdatedPassword456!',
        $user->password
    ))->toBeFalse();

    expect(
        $user->tokens()
            ->orderBy('id')
            ->pluck('id')
            ->all()
    )->toBe($originalTokenIds);

    expect($otherUser->tokens()->count())->toBe(1);

    assertApiTestTokenRemainsValid($user, $firstToken);
    assertApiTestTokenRemainsValid($user, $secondToken);
    assertApiTestTokenRemainsValid($otherUser, $otherUserToken);
});
