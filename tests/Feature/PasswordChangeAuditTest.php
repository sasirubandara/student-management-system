<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\ProfileService;
use App\Services\SessionLifecycleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function passwordAuditUser(array $attributes = []): User
{
    return User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('OriginalPassword123!'),
        'remember_token' => Str::random(60),
        ...$attributes,
    ])->refresh();
}

function passwordAuditPayload(): array
{
    return [
        'current_password' => 'OriginalPassword123!',
        'password' => 'UpdatedPassword456!',
        'password_confirmation' => 'UpdatedPassword456!',
    ];
}

it('records exactly one minimal password change event for the authenticated account', function (string $role): void {
    $user = passwordAuditUser(['role' => $role]);
    $user->createToken('password-audit', ['read']);

    $this->actingAs($user)
        ->withHeader('User-Agent', 'SyntheticPasswordAuditClient')
        ->put(route('profile.password.update'), passwordAuditPayload())
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('password_success');

    $this->assertAuthenticatedAs($user, 'web');

    expect(Hash::check('UpdatedPassword456!', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);

    $events = AuditLog::query()->where('event', 'auth.password_changed')->get();

    expect($events)->toHaveCount(1);

    $event = $events->sole();

    expect($event->user_id)->toBe($user->getKey())
        ->and($event->auditable_type)->toBe($user->getMorphClass())
        ->and($event->auditable_id)->toBe($user->getKey())
        ->and($event->properties)->toBe([])
        ->and($event->ip_address)->toBeNull()
        ->and($event->user_agent)->toBeNull();
})->with([
    'administrator' => [User::ROLE_ADMIN],
    'staff' => [User::ROLE_STAFF],
]);

it('attributes a self-service password change to the verified account without a web guard', function (): void {
    $user = passwordAuditUser();
    $this->actingAsGuest('web');

    app(ProfileService::class)->updatePassword($user, 'OriginalPassword123!', 'UpdatedPassword456!');

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'auth.password_changed',
        'user_id' => $user->getKey(),
        'auditable_type' => $user->getMorphClass(),
        'auditable_id' => $user->getKey(),
    ]);
});

it('does not audit rejected password changes as successful', function (array $overrides, string $field): void {
    $user = passwordAuditUser();
    $originalHash = $user->password;
    $version = $user->auth_version;
    $token = $user->createToken('rejected-password-change', ['read'])->accessToken;

    $this->actingAs($user)
        ->from(route('profile.edit'))
        ->put(route('profile.password.update'), [...passwordAuditPayload(), ...$overrides])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasErrorsIn('updatePassword', [$field]);

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.password_changed']);
    $user->refresh();

    expect($user->password)->toBe($originalHash)
        ->and($user->auth_version)->toBe($version)
        ->and($user->tokens()->whereKey($token->getKey())->exists())->toBeTrue();
})->with([
    'wrong current password' => [['current_password' => 'WrongPassword123!'], 'current_password'],
    'confirmation mismatch' => [['password_confirmation' => 'DifferentPassword123!'], 'password'],
    'short password' => [['password' => 'Short1!', 'password_confirmation' => 'Short1!'], 'password'],
    'password reuse' => [[
        'password' => 'OriginalPassword123!',
        'password_confirmation' => 'OriginalPassword123!',
    ], 'password'],
]);

it('does not record a password change for a blocked web request', function (bool $guest): void {
    if ($guest) {
        $this->actingAsGuest('web');
    } else {
        $this->actingAs(passwordAuditUser(['is_active' => false]));
    }

    $this->put(route('profile.password.update'), passwordAuditPayload())
        ->assertRedirect(route('login'));

    $this->assertGuest('web');
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.password_changed']);
})->with([
    'guest' => [true],
    'inactive account' => [false],
]);

it('leaves no password change event when session revocation fails', function (): void {
    $user = passwordAuditUser();
    $originalHash = $user->password;

    $this->partialMock(SessionLifecycleService::class)
        ->shouldReceive('revokeDatabaseSessions')
        ->once()
        ->andThrow(new RuntimeException('Simulated session revocation failure.'));

    expect(fn () => app(ProfileService::class)->updatePassword(
        $user,
        'OriginalPassword123!',
        'UpdatedPassword456!'
    ))->toThrow(RuntimeException::class, 'Simulated session revocation failure.');

    expect($user->fresh()->password)->toBe($originalHash);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.password_changed']);
});

it('rolls back the entire password lifecycle when the inserted audit event fails', function (): void {
    config([
        'session.driver' => 'database',
        'session.connection' => config('database.default'),
        'session.table' => 'sessions',
    ]);

    $user = passwordAuditUser();
    $this->actingAs($user);
    $originalHash = $user->password;
    $rememberToken = $user->getRememberToken();
    $version = $user->auth_version;
    $token = $user->createToken('password-rollback', ['read'])->accessToken;
    $sessionId = Str::random(40);

    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'payload' => base64_encode('{}'),
        'last_activity' => now()->timestamp,
    ]);

    $observed = false;

    AuditLog::created(function (AuditLog $entry) use ($user, $sessionId, &$observed): void {
        if ($entry->event !== 'auth.password_changed') {
            return;
        }

        $observed = $user->tokens()->doesntExist()
            && DB::table('sessions')->where('id', $sessionId)->doesntExist();

        throw new RuntimeException('Simulated password audit failure.');
    });

    expect(fn () => app(ProfileService::class)->updatePassword(
        $user,
        'OriginalPassword123!',
        'UpdatedPassword456!'
    ))->toThrow(RuntimeException::class, 'Simulated password audit failure.');

    $user->refresh();

    expect($observed)->toBeTrue()
        ->and($user->password)->toBe($originalHash)
        ->and($user->getRememberToken())->toBe($rememberToken)
        ->and($user->auth_version)->toBe($version)
        ->and($user->tokens()->whereKey($token->getKey())->exists())->toBeTrue();

    $this->assertDatabaseHas('sessions', ['id' => $sessionId, 'user_id' => $user->getKey()]);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.password_changed']);
});

it('rolls back a password change when a model listener cancels the audit insert', function (): void {
    $user = passwordAuditUser();
    $originalHash = $user->password;
    $version = $user->auth_version;
    $token = $user->createToken('cancelled-audit', ['read'])->accessToken;

    AuditLog::creating(static fn (AuditLog $entry): bool => $entry->event !== 'auth.password_changed');

    expect(fn () => app(ProfileService::class)->updatePassword(
        $user,
        'OriginalPassword123!',
        'UpdatedPassword456!'
    ))->toThrow(RuntimeException::class, 'Password change audit entry was not saved.');

    $user->refresh();

    expect($user->password)->toBe($originalHash)
        ->and($user->auth_version)->toBe($version)
        ->and($user->tokens()->whereKey($token->getKey())->exists())->toBeTrue();

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.password_changed']);
});
