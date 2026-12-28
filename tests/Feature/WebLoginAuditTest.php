<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

beforeEach(function (): void {
    $this->actingAsGuest('web');
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);
});

it('records an anonymous web login rejection without identifying the attempted account', function (
    bool $exists,
    bool $active,
    string $role,
    string $password
): void {
    $email = 'audit-login@example.test';

    if ($exists) {
        User::factory()->create([
            'email' => $email,
            'role' => $role,
            'is_active' => $active,
            'password' => Hash::make('OriginalPassword123!'),
        ]);
    }

    $this->withHeader('User-Agent', 'SyntheticAuditClient/1.0')
        ->from(route('login'))
        ->post(route('login.store'), [
            'email' => $email,
            'password' => $password,
            'remember' => true,
        ])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors([
            'email' => 'The provided credentials do not match our records.',
        ]);

    $this->assertGuest('web');
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_succeeded']);

    $events = AuditLog::query()->where('event', 'auth.login_failed')->get();

    expect($events)->toHaveCount(1);

    $event = $events->sole();

    expect($event->user_id)->toBeNull()
        ->and($event->auditable_type)->toBeNull()
        ->and($event->auditable_id)->toBeNull()
        ->and($event->properties)->toBe([])
        ->and($event->ip_address)->toBeNull()
        ->and($event->user_agent)->toBeNull();
})->with([
    'unknown email' => [false, true, User::ROLE_STAFF, 'OriginalPassword123!'],
    'incorrect password' => [true, true, User::ROLE_ADMIN, 'IncorrectPassword123!'],
    'inactive account' => [true, false, User::ROLE_STAFF, 'OriginalPassword123!'],
    'unsupported role' => [true, true, 'unsupported-role', 'OriginalPassword123!'],
]);

it('bounds web login failure events across different emails from the same IP', function (): void {
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => "audit-{$attempt}@example.test",
                'password' => 'IncorrectPassword123!',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
    }

    $this->post(route('login.store'), [
        'email' => 'audit-6@example.test',
        'password' => 'IncorrectPassword123!',
    ])->assertStatus(429)->assertHeader('Retry-After');

    $this->assertGuest('web');

    expect(AuditLog::query()->where('event', 'auth.login_failed')->count())->toBe(1);
});

it('keeps web login failure audit windows independent across IP addresses', function (): void {
    foreach (['192.0.2.10', '192.0.2.11'] as $ip) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->from(route('login'))
            ->post(route('login.store'), [
                'email' => 'audit-login@example.test',
                'password' => 'IncorrectPassword123!',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
    }

    expect(AuditLog::query()->where('event', 'auth.login_failed')->count())->toBe(2);
});

it('opens a new failure audit window after 60 seconds without extending it on repeats', function (): void {
    $this->freezeTime();

    $credentials = [
        'email' => 'audit-login@example.test',
        'password' => 'IncorrectPassword123!',
    ];

    $this->post(route('login.store'), $credentials)->assertSessionHasErrors('email');

    $this->travel(59)->seconds();
    $this->post(route('login.store'), $credentials)->assertSessionHasErrors('email');

    expect(AuditLog::query()->where('event', 'auth.login_failed')->count())->toBe(1);

    $this->travel(1)->second();
    $this->post(route('login.store'), $credentials)->assertSessionHasErrors('email');

    expect(AuditLog::query()->where('event', 'auth.login_failed')->count())->toBe(2);
});

it('does not classify malformed web login requests as credential failures', function (array $payload): void {
    $this->from(route('login'))
        ->post(route('login.store'), $payload)
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors();

    $this->assertGuest('web');
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_failed']);
})->with([
    'invalid email' => [['email' => 'invalid', 'password' => 'IncorrectPassword123!']],
    'missing password' => [['email' => 'audit-login@example.test']],
]);

it('does not classify requests rejected by the login throttle as credential failures', function (): void {
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->post(route('login.store'), [])->assertSessionHasErrors(['email', 'password']);
    }

    $this->post(route('login.store'), [
        'email' => 'audit-login@example.test',
        'password' => 'IncorrectPassword123!',
    ])->assertStatus(429)->assertHeader('Retry-After');

    $this->assertGuest('web');
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_failed']);
});

it('preserves successful web login attribution without recording a rejection', function (): void {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('OriginalPassword123!'),
    ]);

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($user, 'web');
    $this->assertDatabaseHas('audit_logs', [
        'event' => 'auth.login_succeeded',
        'user_id' => $user->getKey(),
    ]);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_failed']);
});

it('preserves the generic rejection and the audit window when the audit insert fails', function (): void {
    $writes = 0;

    AuditLog::creating(function (AuditLog $entry) use (&$writes): void {
        if ($entry->event === 'auth.login_failed') {
            $writes++;

            throw new RuntimeException('Simulated audit insert failure.');
        }
    });

    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => 'audit-login@example.test',
                'password' => 'IncorrectPassword123!',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors([
                'email' => 'The provided credentials do not match our records.',
            ]);
    }

    expect($writes)->toBe(1);
    $this->assertGuest('web');
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_failed']);
});

it('skips the audit insert when the failure window cannot be claimed', function (): void {
    Cache::shouldReceive('add')
        ->once()
        ->andThrow(new RuntimeException('Simulated audit cache failure.'));

    app(AuditLogger::class)->recordFailedWebLogin('192.0.2.10');

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_failed']);
});
