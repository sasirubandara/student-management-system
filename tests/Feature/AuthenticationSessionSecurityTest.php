<?php

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SessionLifecycleService;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function configureAuthenticationSecurityDatabaseSessions(): void
{
    config(['session.driver' => 'database']);

    app('session')->forgetDrivers();

    app()->forgetInstance('session.store');

    Facade::clearResolvedInstance('session.store');

    $store = app('session.store');

    app('redirect')->setSession($store);

    Auth::forgetGuards();

    expect($store->getHandler())
        ->toBeInstanceOf(DatabaseSessionHandler::class);

    expect(app('session')->driver())
        ->toBe($store);

    expect(Auth::guard('web')->getSession())
        ->toBe($store);
}

function createAuthenticationSecuritySession(
    User $user
): string {
    $sessionId = Str::random(40);

    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Authentication security test',
        'payload' => base64_encode('{}'),
        'last_activity' => now()->timestamp,
    ]);

    return $sessionId;
}

it('revokes database sessions when an account is deactivated', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $firstSession = createAuthenticationSecuritySession($staff);
    $secondSession = createAuthenticationSecuritySession($staff);

    $this->actingAs($admin)
        ->patch(route('users.status.update', $staff), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'));

    expect($staff->fresh()->is_active)->toBeFalse();

    $this->assertDatabaseMissing('sessions', [
        'id' => $firstSession,
    ]);

    $this->assertDatabaseMissing('sessions', [
        'id' => $secondSession,
    ]);
});

it('rotates remembered authentication credentials when an account is deactivated', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $originalToken = Str::random(60);

    $staff->setRememberToken($originalToken);
    $staff->save();

    $this->actingAs($admin)
        ->patch(route('users.status.update', $staff), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'));

    expect($staff->fresh()->getRememberToken())
        ->not->toBe($originalToken);
});

it('preserves unrelated database sessions during account deactivation', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $target = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $otherUser = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $targetSession = createAuthenticationSecuritySession($target);
    $otherSession = createAuthenticationSecuritySession($otherUser);
    $adminSession = createAuthenticationSecuritySession($admin);

    $this->actingAs($admin)
        ->patch(route('users.status.update', $target), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'));

    $this->assertDatabaseMissing('sessions', [
        'id' => $targetSession,
    ]);

    $this->assertDatabaseHas('sessions', [
        'id' => $otherSession,
        'user_id' => $otherUser->id,
    ]);

    $this->assertDatabaseHas('sessions', [
        'id' => $adminSession,
        'user_id' => $admin->id,
    ]);
});

it('does not revoke sessions when an active account status remains unchanged', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $sessionId = createAuthenticationSecuritySession($staff);
    $originalToken = $staff->getRememberToken();

    $this->actingAs($admin)
        ->patch(route('users.status.update', $staff), [
            'is_active' => 1,
        ])
        ->assertRedirect(route('users.index'));

    $this->assertDatabaseHas('sessions', [
        'id' => $sessionId,
        'user_id' => $staff->id,
    ]);

    expect($staff->fresh()->getRememberToken())
        ->toBe($originalToken);
});

it('does not restore revoked sessions when an account is reactivated', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $sessionId = createAuthenticationSecuritySession($staff);
    $originalToken = Str::random(60);

    $staff->setRememberToken($originalToken);
    $staff->save();

    $this->actingAs($admin)
        ->patch(route('users.status.update', $staff), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'));

    $this->actingAs($admin)
        ->patch(route('users.status.update', $staff), [
            'is_active' => 1,
        ])
        ->assertRedirect(route('users.index'));

    expect($staff->fresh()->is_active)->toBeTrue();

    expect($staff->fresh()->getRememberToken())
        ->not->toBe($originalToken);

    $this->assertDatabaseMissing('sessions', [
        'id' => $sessionId,
    ]);
});

it('preserves account sessions when an unauthorized status update is rejected', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $target = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $sessionId = createAuthenticationSecuritySession($target);
    $originalToken = $target->getRememberToken();

    $this->actingAs($staff)
        ->patch(route('users.status.update', $target), [
            'is_active' => 0,
        ])
        ->assertForbidden();

    expect($target->fresh()->is_active)->toBeTrue();

    expect($target->fresh()->getRememberToken())
        ->toBe($originalToken);

    $this->assertDatabaseHas('sessions', [
        'id' => $sessionId,
        'user_id' => $target->id,
    ]);
});

it('revokes existing database sessions after a successful password change', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $firstSession = createAuthenticationSecuritySession($user);
    $secondSession = createAuthenticationSecuritySession($user);

    $this->actingAs($user)
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors();

    expect(Hash::check(
        'UpdatedPassword456!',
        $user->fresh()->password
    ))->toBeTrue();

    $this->assertDatabaseMissing('sessions', [
        'id' => $firstSession,
    ]);

    $this->assertDatabaseMissing('sessions', [
        'id' => $secondSession,
    ]);
});

it('preserves unrelated users database sessions during password changes', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $otherUser = User::factory()->create();

    $userSession = createAuthenticationSecuritySession($user);
    $otherSession = createAuthenticationSecuritySession($otherUser);

    $this->actingAs($user)
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors();

    $this->assertDatabaseMissing('sessions', [
        'id' => $userSession,
    ]);

    $this->assertDatabaseHas('sessions', [
        'id' => $otherSession,
        'user_id' => $otherUser->id,
    ]);
});

it('preserves existing sessions when the current password is incorrect', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $sessionId = createAuthenticationSecuritySession($user);
    $originalHash = $user->password;
    $originalToken = $user->getRememberToken();

    $this->actingAs($user)
        ->from(route('profile.edit'))
        ->put(route('profile.password.update'), [
            'current_password' => 'IncorrectPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasErrorsIn(
            'updatePassword',
            ['current_password']
        );

    $this->assertDatabaseHas('sessions', [
        'id' => $sessionId,
        'user_id' => $user->id,
    ]);

    expect($user->fresh()->password)
        ->toBe($originalHash)
        ->and($user->fresh()->getRememberToken())
        ->toBe($originalToken);
});

it('preserves existing sessions when password confirmation fails', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $sessionId = createAuthenticationSecuritySession($user);
    $originalHash = $user->password;
    $originalToken = $user->getRememberToken();

    $this->actingAs($user)
        ->from(route('profile.edit'))
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'DifferentPassword789!',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasErrorsIn(
            'updatePassword',
            ['password']
        );

    $this->assertDatabaseHas('sessions', [
        'id' => $sessionId,
        'user_id' => $user->id,
    ]);

    expect($user->fresh()->password)
        ->toBe($originalHash)
        ->and($user->fresh()->getRememberToken())
        ->toBe($originalToken);
});

it('retains the current authenticated user after a successful password change', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($user);

    $this->get(route('profile.edit'))
        ->assertOk();
});

it('preserves password change compatibility with non database session drivers', function (): void {
    config(['session.driver' => 'array']);

    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $sessionId = createAuthenticationSecuritySession($user);
    $originalToken = $user->getRememberToken();

    $this->actingAs($user)
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors();

    expect(Hash::check(
        'UpdatedPassword456!',
        $user->fresh()->password
    ))->toBeTrue();

    expect($user->fresh()->getRememberToken())
        ->not->toBe($originalToken);

    $this->assertDatabaseHas('sessions', [
        'id' => $sessionId,
    ]);

    $this->assertAuthenticatedAs($user);
});

it('persists an authenticated login in database session storage', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $this->actingAsGuest();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);

    $sessionId = app('session.store')->getId();

    $this->assertDatabaseHas('sessions', [
        'id' => $sessionId,
        'user_id' => $user->id,
    ]);
});

it('regenerates the session identifier during successful authentication', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $this->actingAsGuest();

    $this->get(route('login'))
        ->assertOk();

    $guestSessionId = app('session.store')->getId();

    $this->assertDatabaseHas('sessions', [
        'id' => $guestSessionId,
    ]);

    $this->withCookie(
        config('session.cookie'),
        $guestSessionId
    )->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])->assertRedirect(route('dashboard'));

    $authenticatedSessionId = app('session.store')->getId();

    expect($authenticatedSessionId)
        ->not->toBe($guestSessionId);

    $this->assertDatabaseMissing('sessions', [
        'id' => $guestSessionId,
    ]);

    $this->assertDatabaseHas('sessions', [
        'id' => $authenticatedSessionId,
        'user_id' => $user->id,
    ]);

    $this->assertAuthenticatedAs($user);
});

it('regenerates the persisted authenticated session after changing a password', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $this->actingAsGuest();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])->assertRedirect(route('dashboard'));

    $originalSessionId = app('session.store')->getId();

    $this->assertDatabaseHas('sessions', [
        'id' => $originalSessionId,
        'user_id' => $user->id,
    ]);

    $otherSessionId = createAuthenticationSecuritySession($user);

    $this->withCookie(
        config('session.cookie'),
        $originalSessionId
    )->put(route('profile.password.update'), [
        'current_password' => 'OriginalPassword123!',
        'password' => 'UpdatedPassword456!',
        'password_confirmation' => 'UpdatedPassword456!',
    ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors();

    $newSessionId = app('session.store')->getId();

    expect($newSessionId)
        ->not->toBe($originalSessionId);

    $this->assertDatabaseMissing('sessions', [
        'id' => $originalSessionId,
    ]);

    $this->assertDatabaseMissing('sessions', [
        'id' => $otherSessionId,
    ]);

    $this->assertDatabaseHas('sessions', [
        'id' => $newSessionId,
        'user_id' => $user->id,
    ]);

    $this->assertAuthenticatedAs($user);

    $this->withCookie(
        config('session.cookie'),
        $newSessionId
    )->get(route('profile.edit'))
        ->assertOk();
});

it('invalidates the persisted authenticated session during logout', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $this->actingAsGuest();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])->assertRedirect(route('dashboard'));

    $authenticatedSessionId = app('session.store')->getId();

    $this->assertDatabaseHas('sessions', [
        'id' => $authenticatedSessionId,
        'user_id' => $user->id,
    ]);

    $this->withCookie(
        config('session.cookie'),
        $authenticatedSessionId
    )->post(route('logout'))
        ->assertRedirect(route('login'));

    $this->assertGuest();

    $this->assertDatabaseMissing('sessions', [
        'id' => $authenticatedSessionId,
    ]);

    $guestSessionId = app('session.store')->getId();

    expect($guestSessionId)
        ->not->toBe($authenticatedSessionId);

    $this->withCookie(
        config('session.cookie'),
        $guestSessionId
    )->get(route('dashboard'))
        ->assertRedirect(route('login'));
});

it('rolls back account deactivation and session revocation when audit logging fails', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    config([
        'session.connection' => config('database.default'),
    ]);

    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $firstSession = createAuthenticationSecuritySession($staff);
    $secondSession = createAuthenticationSecuritySession($staff);
    $originalToken = $staff->getRememberToken();
    $originalVersion = $staff->auth_version;

    $this->mock(AuditLogger::class, function ($mock): void {
        $mock->shouldReceive('record')
            ->once()
            ->andThrow(
                new RuntimeException('Simulated audit logging failure.')
            );
    });

    $this->actingAs($admin)
        ->patch(route('users.status.update', $staff), [
            'is_active' => 0,
        ])
        ->assertStatus(500);

    $staff->refresh();

    expect($staff->isActive())->toBeTrue();

    expect($staff->getRememberToken())
        ->toBe($originalToken);

    expect($staff->auth_version)
        ->toBe($originalVersion);

    $this->assertDatabaseHas('sessions', [
        'id' => $firstSession,
        'user_id' => $staff->id,
    ]);

    $this->assertDatabaseHas('sessions', [
        'id' => $secondSession,
        'user_id' => $staff->id,
    ]);
});

it('rolls back password and remember token changes when session revocation fails', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    config([
        'session.connection' => config('database.default'),
    ]);

    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $sessionId = createAuthenticationSecuritySession($user);
    $originalHash = $user->password;
    $originalToken = $user->getRememberToken();
    $originalVersion = $user->auth_version;

    $lifecycleService = $this->partialMock(
        SessionLifecycleService::class
    );

    $lifecycleService
        ->shouldReceive('revokeDatabaseSessions')
        ->once()
        ->andThrow(
            new RuntimeException('Simulated session revocation failure.')
        );

    $this->actingAs($user)
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertStatus(500);

    $user->refresh();

    expect($user->password)
        ->toBe($originalHash);

    expect($user->getRememberToken())
        ->toBe($originalToken);

    expect($user->auth_version)
        ->toBe($originalVersion);

    expect(Hash::check(
        'OriginalPassword123!',
        $user->password
    ))->toBeTrue();

    expect(Hash::check(
        'UpdatedPassword456!',
        $user->password
    ))->toBeFalse();

    $this->assertDatabaseHas('sessions', [
        'id' => $sessionId,
        'user_id' => $user->id,
    ]);
});

it('restores deleted database sessions when their surrounding transaction fails', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    config([
        'session.connection' => config('database.default'),
    ]);

    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $firstSession = createAuthenticationSecuritySession($user);
    $secondSession = createAuthenticationSecuritySession($user);
    $otherSession = createAuthenticationSecuritySession($otherUser);

    $service = app(SessionLifecycleService::class);

    expect(function () use ($service, $user): void {
        DB::transaction(function () use ($service, $user): void {
            expect($service->revokeDatabaseSessions($user))
                ->toBe(2);

            throw new RuntimeException(
                'Simulated transaction failure.'
            );
        });
    })->toThrow(
        RuntimeException::class,
        'Simulated transaction failure.'
    );

    $this->assertDatabaseHas('sessions', [
        'id' => $firstSession,
        'user_id' => $user->id,
    ]);

    $this->assertDatabaseHas('sessions', [
        'id' => $secondSession,
        'user_id' => $user->id,
    ]);

    $this->assertDatabaseHas('sessions', [
        'id' => $otherSession,
        'user_id' => $otherUser->id,
    ]);
});

it('preserves an explicitly excluded database session during revocation', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $preservedSession = createAuthenticationSecuritySession($user);
    $revokedSession = createAuthenticationSecuritySession($user);
    $otherSession = createAuthenticationSecuritySession($otherUser);

    $deletedCount = app(SessionLifecycleService::class)
        ->revokeDatabaseSessions(
            $user,
            $preservedSession
        );

    expect($deletedCount)->toBe(1);

    $this->assertDatabaseHas('sessions', [
        'id' => $preservedSession,
        'user_id' => $user->id,
    ]);

    $this->assertDatabaseMissing('sessions', [
        'id' => $revokedSession,
    ]);

    $this->assertDatabaseHas('sessions', [
        'id' => $otherSession,
        'user_id' => $otherUser->id,
    ]);
});

it('does not delete database sessions when a non database session driver is configured', function (): void {
    config(['session.driver' => 'array']);

    $user = User::factory()->create();

    $sessionId = createAuthenticationSecuritySession($user);

    $deletedCount = app(SessionLifecycleService::class)
        ->revokeDatabaseSessions($user);

    expect($deletedCount)->toBe(0);

    $this->assertDatabaseHas('sessions', [
        'id' => $sessionId,
        'user_id' => $user->id,
    ]);
});

it('safely handles repeated database session revocation', function (): void {
    configureAuthenticationSecurityDatabaseSessions();

    $user = User::factory()->create();

    $sessionId = createAuthenticationSecuritySession($user);

    $service = app(SessionLifecycleService::class);

    expect($service->revokeDatabaseSessions($user))
        ->toBe(1);

    expect($service->revokeDatabaseSessions($user))
        ->toBe(0);

    $this->assertDatabaseMissing('sessions', [
        'id' => $sessionId,
    ]);
});
