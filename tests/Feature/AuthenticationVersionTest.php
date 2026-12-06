<?php

use App\Models\User;
use Illuminate\Support\Facades\Schema;

it('provides an authentication version column for user accounts', function (): void {
    expect(Schema::hasColumn('users', 'auth_version'))
        ->toBeTrue();
});

it('initializes new user accounts with authentication version one', function (): void {
    $user = User::factory()->create();

    expect($user->auth_version)
        ->toBe(1)
        ->and($user->fresh()->auth_version)
        ->toBe(1);

    $this->assertDatabaseHas('users', [
        'id' => $user->id,
        'auth_version' => 1,
    ]);
});

it('initializes unsaved user models with authentication version one', function (): void {
    $user = new User;

    expect($user->auth_version)
        ->toBe(1);
});

it('casts authentication versions to integers', function (): void {
    $user = User::factory()->create();

    $user->forceFill([
        'auth_version' => '5',
    ])->save();

    expect($user->fresh()->auth_version)
        ->toBeInt()
        ->toBe(5);
});

it('prevents mass assignment of authentication versions', function (): void {
    $user = User::factory()->create();

    expect($user->isFillable('auth_version'))
        ->toBeFalse();
});

it('excludes authentication versions from serialized user information', function (): void {
    $user = User::factory()->create();

    expect($user->toArray())
        ->not->toHaveKey('auth_version');

    expect(json_decode($user->toJson(), true))
        ->not->toHaveKey('auth_version');
});

it('preserves authentication versions during ordinary user information updates', function (): void {
    $user = User::factory()->create();

    $user->forceFill([
        'auth_version' => 3,
    ])->save();

    $user->update([
        'name' => 'Updated User Name',
    ]);

    expect($user->fresh()->auth_version)
        ->toBe(3);
});

it('increments the authentication version after a successful password change', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $originalVersion = $user->auth_version;

    $this->actingAs($user)
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors();

    expect($user->fresh()->auth_version)
        ->toBe($originalVersion + 1);
});

it('preserves the authentication version when password validation fails', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $originalVersion = $user->auth_version;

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

    expect($user->fresh()->auth_version)
        ->toBe($originalVersion);
});

it('increments the authentication version when an account is deactivated', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $originalVersion = $staff->auth_version;

    $this->actingAs($admin)
        ->patch(route('users.status.update', $staff), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'));

    expect($staff->fresh()->auth_version)
        ->toBe($originalVersion + 1);

    expect($staff->fresh()->is_active)
        ->toBeFalse();
});

it('preserves the authentication version when an account is reactivated', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => false,
    ]);

    $staff->forceFill([
        'auth_version' => 4,
    ])->save();

    $this->actingAs($admin)
        ->patch(route('users.status.update', $staff), [
            'is_active' => 1,
        ])
        ->assertRedirect(route('users.index'));

    expect($staff->fresh()->auth_version)
        ->toBe(4);

    expect($staff->fresh()->is_active)
        ->toBeTrue();
});

it('preserves the authentication version when account status remains unchanged', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $originalVersion = $staff->auth_version;

    $this->actingAs($admin)
        ->patch(route('users.status.update', $staff), [
            'is_active' => 1,
        ])
        ->assertRedirect(route('users.index'));

    expect($staff->fresh()->auth_version)
        ->toBe($originalVersion);
});

it('preserves the authentication version when an unauthorized status update is rejected', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $target = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $originalVersion = $target->auth_version;

    $this->actingAs($staff)
        ->patch(route('users.status.update', $target), [
            'is_active' => 0,
        ])
        ->assertForbidden();

    expect($target->fresh()->auth_version)
        ->toBe($originalVersion);
});

it('does not modify unrelated authentication versions during account deactivation', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $target = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $otherUser = User::factory()->create();

    $adminVersion = $admin->auth_version;
    $otherVersion = $otherUser->auth_version;
    $targetVersion = $target->auth_version;

    $this->actingAs($admin)
        ->patch(route('users.status.update', $target), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'));

    expect($target->fresh()->auth_version)
        ->toBe($targetVersion + 1);

    expect($admin->fresh()->auth_version)
        ->toBe($adminVersion);

    expect($otherUser->fresh()->auth_version)
        ->toBe($otherVersion);
});

it('increments authentication versions for successive security lifecycle changes', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $originalVersion = $staff->auth_version;

    for ($cycle = 1; $cycle <= 2; $cycle++) {
        $this->actingAs($admin)
            ->patch(route('users.status.update', $staff), [
                'is_active' => 0,
            ])
            ->assertRedirect(route('users.index'));

        expect($staff->fresh()->auth_version)
            ->toBe($originalVersion + $cycle);

        $this->actingAs($admin)
            ->patch(route('users.status.update', $staff), [
                'is_active' => 1,
            ])
            ->assertRedirect(route('users.index'));

        expect($staff->fresh()->auth_version)
            ->toBe($originalVersion + $cycle);
    }
});

it('binds the current authentication version after successful login', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $user->forceFill([
        'auth_version' => 4,
    ])->save();

    $this->actingAsGuest();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('auth.version', 4);

    $this->assertAuthenticatedAs($user);
});

it('binds the incremented authentication version after a successful password change', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $user->forceFill([
        'auth_version' => 3,
    ])->save();

    $this->actingAs($user)
        ->withSession([
            'auth.version' => 3,
        ])
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('auth.version', 4);

    expect($user->fresh()->auth_version)
        ->toBe(4);

    $this->assertAuthenticatedAs($user);
});

it('does not bind an authentication version when login fails', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $this->actingAsGuest();

    $this->from(route('login'))
        ->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'IncorrectPassword123!',
        ])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email')
        ->assertSessionMissing('auth.version');

    $this->assertGuest();
});

it('allows protected web requests with a matching authentication version', function (): void {
    $user = User::factory()->create();

    $user->forceFill([
        'auth_version' => 4,
    ])->save();

    $this->actingAs($user)
        ->withSession([
            'auth.version' => 4,
        ])
        ->get(route('dashboard'))
        ->assertOk();

    $this->assertAuthenticatedAs($user);
});

it('rejects protected web requests with an outdated authentication version', function (): void {
    $user = User::factory()->create();

    $user->forceFill([
        'auth_version' => 4,
    ])->save();

    $this->actingAs($user)
        ->withSession([
            'auth.version' => 3,
        ])
        ->get(route('dashboard'))
        ->assertRedirect(route('login'))
        ->assertSessionMissing('auth.version');

    $this->assertGuest('web');
});

it('requires fresh authentication when the session version is missing', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user);

    session()->forget('auth.version');

    $this->get(route('dashboard'))
        ->assertRedirect(route('login'));

    $this->assertGuest('web');
});

it('rejects authentication versions with invalid data types', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession([
            'auth.version' => (string) $user->auth_version,
        ])
        ->get(route('dashboard'))
        ->assertRedirect(route('login'));

    $this->assertGuest('web');
});

it('preserves current remember credentials when an outdated session is rejected', function (): void {
    $user = User::factory()->create();

    $user->forceFill([
        'auth_version' => 4,
    ])->save();

    $originalToken = $user->getRememberToken();

    $this->actingAs($user)
        ->withSession([
            'auth.version' => 3,
        ])
        ->get(route('dashboard'))
        ->assertRedirect(route('login'));

    $this->assertGuest('web');

    expect($user->fresh()->getRememberToken())
        ->toBe($originalToken);
});

it('rejects outdated authentication state after an account is reactivated', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $originalVersion = $staff->auth_version;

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

    $staff->refresh();

    expect($staff->isActive())->toBeTrue();

    expect($staff->auth_version)
        ->toBe($originalVersion + 1);

    $this->actingAs($staff)
        ->withSession([
            'auth.version' => $originalVersion,
        ])
        ->get(route('dashboard'))
        ->assertRedirect(route('login'));

    $this->assertGuest('web');
});

it('allows protected requests after binding the updated password authentication version', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $originalVersion = $user->auth_version;

    $this->actingAs($user)
        ->put(route('profile.password.update'), [
            'current_password' => 'OriginalPassword123!',
            'password' => 'UpdatedPassword456!',
            'password_confirmation' => 'UpdatedPassword456!',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas(
            'auth.version',
            $originalVersion + 1
        );

    $this->get(route('profile.edit'))
        ->assertOk();

    $this->assertAuthenticatedAs($user);
});

it('protects account profile information from outdated authenticated sessions', function (): void {
    $user = User::factory()->create();

    $user->forceFill([
        'auth_version' => 5,
    ])->save();

    $this->actingAs($user)
        ->withSession([
            'auth.version' => 4,
        ])
        ->get(route('profile.edit'))
        ->assertRedirect(route('login'));

    $this->assertGuest('web');
});
