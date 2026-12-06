<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('allows supported active account roles to authenticate', function (
    string $role
): void {
    $user = User::factory()->create([
        'role' => $role,
        'is_active' => true,
        'password' => Hash::make('EligibilityTest123!'),
    ]);

    $this->actingAsGuest();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'EligibilityTest123!',
    ])->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user);

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'auth.login_succeeded',
        'user_id' => $user->id,
    ]);
})->with([
    'administrator' => [User::ROLE_ADMIN],
    'staff' => [User::ROLE_STAFF],
]);

it('rejects authentication for unsupported account roles', function (
    bool $remember
): void {
    $user = User::factory()->create([
        'role' => 'unsupported-role',
        'is_active' => true,
        'password' => Hash::make('EligibilityTest123!'),
    ]);

    $originalRememberToken = $user->getRememberToken();

    $this->actingAsGuest();

    $this->from(route('login'))
        ->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'EligibilityTest123!',
            'remember' => $remember,
        ])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');

    $this->assertGuest();

    expect($user->fresh()->getRememberToken())
        ->toBe($originalRememberToken);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'auth.login_succeeded',
        'user_id' => $user->id,
    ]);
})->with([
    'ordinary login' => [false],
    'remembered login' => [true],
]);

it('allows supported active account roles to access personal application pages', function (
    string $role,
    string $routeName
): void {
    $user = User::factory()->create([
        'role' => $role,
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->get(route($routeName))
        ->assertOk();

    $this->assertAuthenticatedAs($user);
})->with([
    'administrator' => [User::ROLE_ADMIN],
    'staff' => [User::ROLE_STAFF],
])->with([
    'dashboard' => ['dashboard'],
    'profile' => ['profile.edit'],
    'notifications' => ['notifications.index'],
]);

it('denies unsupported account roles access to personal application pages', function (
    string $routeName
): void {
    $user = User::factory()->create([
        'role' => 'unsupported-role',
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->get(route($routeName))
        ->assertForbidden();
})->with([
    'dashboard' => ['dashboard'],
    'profile' => ['profile.edit'],
    'notifications' => ['notifications.index'],
]);

it('prevents unsupported account roles from modifying personal profiles', function (): void {
    $user = User::factory()->create([
        'name' => 'Original Profile Name',
        'role' => 'unsupported-role',
        'is_active' => true,
    ]);

    $originalAuditCount = AuditLog::query()->count();

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Attempted Profile Modification',
            'email' => $user->email,
        ])
        ->assertForbidden();

    expect($user->fresh()->name)
        ->toBe('Original Profile Name');

    expect(AuditLog::query()->count())
        ->toBe($originalAuditCount);
});

it('allows authenticated unsupported account roles to log out', function (): void {
    $user = User::factory()->create([
        'role' => 'unsupported-role',
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->post(route('logout'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});
