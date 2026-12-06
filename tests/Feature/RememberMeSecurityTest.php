<?php

use App\Listeners\BindAuthenticationVersion;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

function resetRememberMeAuthenticationState(): void
{
    $session = app('session.store');

    $session->invalidate();
    $session->save();

    Auth::forgetGuards();

    app()->forgetInstance('auth.driver');

    Auth::shouldUse('web');
}

function loginWithRememberMe(
    TestCase $test,
    User $user
): string {
    $test->actingAsGuest();

    $cookieName = Auth::guard('web')->getRecallerName();

    $response = $test->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
        'remember' => true,
    ]);

    $response
        ->assertRedirect(route('dashboard'))
        ->assertCookie($cookieName);

    $test->assertAuthenticatedAs($user);

    $cookie = $response->getCookie($cookieName);

    expect($cookie)->not->toBeNull();

    return $cookie->getValue();
}

it('issues a persistent authentication cookie when remember me is enabled', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $this->actingAsGuest();

    $cookieName = Auth::guard('web')->getRecallerName();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
        'remember' => true,
    ]);

    $response
        ->assertRedirect(route('dashboard'))
        ->assertCookie($cookieName)
        ->assertSessionHas('auth.version', $user->auth_version);

    $cookie = $response->getCookie($cookieName);

    expect($cookie)->not->toBeNull();

    expect($cookie->isHttpOnly())->toBeTrue();

    expect($cookie->getExpiresTime())
        ->toBeGreaterThan(now()->timestamp);

    $this->assertAuthenticatedAs($user);
});

it('does not issue a persistent authentication cookie when remember me is disabled', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $this->actingAsGuest();

    $cookieName = Auth::guard('web')->getRecallerName();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
        'remember' => false,
    ])
        ->assertRedirect(route('dashboard'))
        ->assertCookieMissing($cookieName)
        ->assertSessionHas('auth.version', $user->auth_version);

    $this->assertAuthenticatedAs($user);
});

it('binds the current authentication version during remembered authentication', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $user->forceFill([
        'auth_version' => 4,
    ])->save();

    $this->actingAsGuest();

    $cookieName = Auth::guard('web')->getRecallerName();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
        'remember' => true,
    ])->assertRedirect(route('dashboard'));

    $cookie = $response->getCookie($cookieName);

    expect($cookie)->not->toBeNull();

    $rememberCookie = $cookie->getValue();

    resetRememberMeAuthenticationState();

    expect(app('session.store')->has('auth.version'))
        ->toBeFalse();

    expect(Auth::guard('web')->hasUser())
        ->toBeFalse();

    $this->withCookie($cookieName, $rememberCookie)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSessionHas('auth.version', 4);

    $this->assertAuthenticatedAs($user);

    expect(Auth::guard('web')->viaRemember())
        ->toBeTrue();
});

it('does not bind web authentication state for a non web login event', function (): void {
    $user = User::factory()->create();

    $this->actingAsGuest();

    app(BindAuthenticationVersion::class)->handle(
        new Login('sanctum', $user, false)
    );

    expect(app('session.store')->has('auth.version'))
        ->toBeFalse();
});

it('rejects previous remembered authentication after a successful password change', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $rememberCookie = loginWithRememberMe($this, $user);

    $cookieName = Auth::guard('web')->getRecallerName();

    $originalToken = $user->fresh()->getRememberToken();
    $originalVersion = $user->auth_version;

    $this->put(route('profile.password.update'), [
        'current_password' => 'OriginalPassword123!',
        'password' => 'UpdatedPassword456!',
        'password_confirmation' => 'UpdatedPassword456!',
    ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors();

    $user->refresh();

    expect($user->getRememberToken())
        ->not->toBe($originalToken);

    expect($user->auth_version)
        ->toBe($originalVersion + 1);

    expect(Hash::check(
        'UpdatedPassword456!',
        $user->password
    ))->toBeTrue();

    resetRememberMeAuthenticationState();

    $this->withCookie($cookieName, $rememberCookie)
        ->get(route('dashboard'))
        ->assertRedirect(route('login'))
        ->assertSessionMissing('auth.version');

    $this->assertGuest('web');
});

it('rejects revoked remembered authentication following account status changes', function (bool $reactivate): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $rememberCookie = loginWithRememberMe($this, $staff);

    $cookieName = Auth::guard('web')->getRecallerName();

    $originalToken = $staff->fresh()->getRememberToken();
    $originalVersion = $staff->auth_version;

    resetRememberMeAuthenticationState();

    $this->actingAs($admin)
        ->patch(route('users.status.update', $staff), [
            'is_active' => 0,
        ])
        ->assertRedirect(route('users.index'));

    $staff->refresh();

    expect($staff->isActive())->toBeFalse();

    expect($staff->getRememberToken())
        ->not->toBe($originalToken);

    expect($staff->auth_version)
        ->toBe($originalVersion + 1);

    $revokedToken = $staff->getRememberToken();

    if ($reactivate) {
        $this->actingAs($admin)
            ->patch(route('users.status.update', $staff), [
                'is_active' => 1,
            ])
            ->assertRedirect(route('users.index'));

        $staff->refresh();

        expect($staff->isActive())->toBeTrue();

        expect($staff->getRememberToken())
            ->toBe($revokedToken);

        expect($staff->auth_version)
            ->toBe($originalVersion + 1);
    }

    resetRememberMeAuthenticationState();

    $this->withCookie($cookieName, $rememberCookie)
        ->get(route('dashboard'))
        ->assertRedirect(route('login'))
        ->assertSessionMissing('auth.version');

    $this->assertGuest('web');
})->with([
    'account deactivation' => [false],
    'account deactivation followed by reactivation' => [true],
]);

it('preserves valid remembered authentication during ordinary profile updates', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $rememberCookie = loginWithRememberMe($this, $user);

    $cookieName = Auth::guard('web')->getRecallerName();

    $originalToken = $user->fresh()->getRememberToken();
    $originalVersion = $user->auth_version;

    $this->patch(route('profile.update'), [
        'name' => 'Updated Profile Name',
        'email' => $user->email,
    ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors();

    $user->refresh();

    expect($user->name)
        ->toBe('Updated Profile Name');

    expect($user->getRememberToken())
        ->toBe($originalToken);

    expect($user->auth_version)
        ->toBe($originalVersion);

    resetRememberMeAuthenticationState();

    $this->withCookie($cookieName, $rememberCookie)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSessionHas('auth.version', $originalVersion);

    $this->assertAuthenticatedAs($user);

    expect(Auth::guard('web')->viaRemember())
        ->toBeTrue();
});

it('preserves valid remembered authentication when a password change fails', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $rememberCookie = loginWithRememberMe($this, $user);

    $cookieName = Auth::guard('web')->getRecallerName();

    $user->refresh();

    $originalToken = $user->getRememberToken();
    $originalVersion = $user->auth_version;
    $originalHash = $user->password;

    $this->from(route('profile.edit'))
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

    $user->refresh();

    expect($user->password)
        ->toBe($originalHash);

    expect($user->getRememberToken())
        ->toBe($originalToken);

    expect($user->auth_version)
        ->toBe($originalVersion);

    resetRememberMeAuthenticationState();

    $this->withCookie($cookieName, $rememberCookie)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSessionHas('auth.version', $originalVersion);

    $this->assertAuthenticatedAs($user);

    expect(Auth::guard('web')->viaRemember())
        ->toBeTrue();
});
