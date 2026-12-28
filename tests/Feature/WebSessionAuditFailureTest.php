<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;

function webSessionAuditDatabase(): void
{
    config([
        'session.driver' => 'database',
        'session.connection' => config('database.default'),
        'session.table' => 'sessions',
    ]);

    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    Facade::clearResolvedInstance('session.store');
    app('redirect')->setSession(app('session.store'));
    Auth::forgetGuards();
}

function webSessionAuditFailure(string $event, string $mode): void
{
    AuditLog::creating(static function (AuditLog $entry) use ($event, $mode): bool {
        if ($entry->event !== $event) {
            return true;
        }

        if ($mode === 'cancel') {
            return false;
        }

        throw new RuntimeException('Synthetic private audit failure detail');
    });

    Log::spy();

    if ($mode === 'diagnostics') {
        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('Diagnostic unavailable'));
    }
}

function assertWebSessionAuditWarning(string $mode): void
{
    if ($mode !== 'diagnostics') {
        Log::shouldHaveReceived('warning')
            ->once()
            ->with('Unable to record a web authentication event.');
    }
}

dataset('web session audit failures', [
    'cancelled insert' => ['cancel'],
    'storage exception' => ['exception'],
    'storage and diagnostic exceptions' => ['diagnostics'],
]);

it('preserves a verified login and rotates its persisted session during audit failure', function (string $mode): void {
    webSessionAuditDatabase();
    $user = User::factory()->create(['password' => 'OriginalPassword123!', 'is_active' => true]);
    $this->actingAsGuest('web');
    $this->get(route('login'))->assertOk();
    $guestId = session()->getId();

    webSessionAuditFailure('auth.login_succeeded', $mode);

    $this->withCookie(config('session.cookie'), $guestId)
        ->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'OriginalPassword123!',
        ])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('auth.version', $user->auth_version);

    $this->assertAuthenticatedAs($user, 'web');
    expect(session()->getId())->not->toBe($guestId);
    $this->assertDatabaseMissing('sessions', ['id' => $guestId]);
    $this->assertDatabaseHas('sessions', ['id' => session()->getId(), 'user_id' => $user->id]);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_succeeded']);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_failed']);
    assertWebSessionAuditWarning($mode);
})->with('web session audit failures');

it('invalidates the persisted session and completes logout during audit failure', function (string $mode): void {
    webSessionAuditDatabase();
    $user = User::factory()->create(['password' => 'OriginalPassword123!', 'is_active' => true]);
    $this->actingAsGuest('web');

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
        'remember' => true,
    ])->assertRedirect(route('dashboard'));

    $id = session()->getId();
    $csrf = session()->token();
    $remember = $user->fresh()->getRememberToken();
    $this->assertDatabaseHas('sessions', ['id' => $id, 'user_id' => $user->id]);

    webSessionAuditFailure('auth.logged_out', $mode);

    $this->withCookie(config('session.cookie'), $id)
        ->post(route('logout'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'You have been logged out successfully.')
        ->assertSessionMissing('auth.version');

    $this->assertGuest('web');
    expect(session()->getId())->not->toBe($id)
        ->and(session()->token())->not->toBe($csrf)
        ->and($user->fresh()->getRememberToken())->not->toBe($remember);

    $this->assertDatabaseMissing('sessions', ['id' => $id]);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.logged_out']);
    $this->withCookie(config('session.cookie'), $id)
        ->get(route('dashboard'))
        ->assertRedirect(route('login'));

    assertWebSessionAuditWarning($mode);
})->with('web session audit failures');

it('records logout after clearing the guard while retaining the departing actor', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    $cleared = false;

    AuditLog::creating(function (AuditLog $entry) use (&$cleared): void {
        if ($entry->event === 'auth.logged_out') {
            $cleared = Auth::guard('web')->guest() && ! session()->has('auth.version');
        }
    });

    $this->post(route('logout'))->assertRedirect(route('login'));

    expect($cleared)->toBeTrue()
        ->and(AuditLog::query()->where('event', 'auth.logged_out')->sole()->user_id)->toBe($user->id);
});

it('warns once when an anonymous rejection audit insert is cancelled', function (): void {
    $this->actingAsGuest('web');
    webSessionAuditFailure('auth.login_failed', 'cancel');

    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $this->from(route('login'))->post(route('login.store'), [
            'email' => 'missing@example.test',
            'password' => 'WrongPassword123!',
        ])->assertRedirect(route('login'))->assertSessionHasErrors('email');
    }

    $this->assertGuest('web');
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_failed']);
    assertWebSessionAuditWarning('cancel');
});

it('keeps ordinary login audit entries unique and attributed', function (): void {
    $user = User::factory()->create(['password' => 'OriginalPassword123!', 'is_active' => true]);
    $this->actingAsGuest('web');

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])->assertRedirect(route('dashboard'));

    $entry = AuditLog::query()->where('event', 'auth.login_succeeded')->sole();

    expect($entry->user_id)->toBe($user->id)
        ->and($entry->properties)->toBe([]);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_failed']);
});
