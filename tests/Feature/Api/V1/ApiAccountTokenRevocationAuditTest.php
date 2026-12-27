<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

function bulkAuditAccount(string $role = User::ROLE_STAFF, bool $active = true): User
{
    return User::factory()->create([
        'role' => $role,
        'is_active' => $active,
        'password' => Hash::make('OriginalPassword123!'),
    ])->refresh();
}

function bulkAuditPasswordPayload(): array
{
    return [
        'current_password' => 'OriginalPassword123!',
        'password' => 'UpdatedPassword456!',
        'password_confirmation' => 'UpdatedPassword456!',
    ];
}

dataset('bulk audit operations', [
    'password change' => ['password_changed', 'auth.password_changed'],
    'administrator deactivation' => ['account_deactivated', 'user.status_updated'],
]);

it('records one minimal account-wide revocation event with the actual deleted count', function (
    string $reason,
    string $primaryEvent,
    int $count
): void {
    $owner = bulkAuditAccount();
    $admin = bulkAuditAccount(User::ROLE_ADMIN);
    $actor = $reason === 'password_changed' ? $owner : $admin;
    $unrelated = $admin->createToken('unrelated', ['read']);
    $credentials = [$owner->createToken('current', ['read'])->plainTextToken];

    if ($count === 3) {
        $credentials[] = $owner->createToken('limited', [])->plainTextToken;
        $credentials[] = $owner->createToken('expired', ['read'], now()->subDay())->plainTextToken;
    }

    $this->actingAs($actor)->withHeader('User-Agent', 'SyntheticBulkAuditClient');

    if ($reason === 'password_changed') {
        $this->put(route('profile.password.update'), bulkAuditPasswordPayload())
            ->assertRedirect(route('profile.edit'))->assertSessionHas('password_success');
    } else {
        $this->patch(route('users.status.update', $owner), ['is_active' => false])
            ->assertRedirect(route('users.index'))->assertSessionHas('success');
        expect($owner->fresh()->isActive())->toBeFalse();
    }

    expect($owner->tokens()->count())->toBe(0)
        ->and($admin->tokens()->sole()->getKey())->toBe($unrelated->accessToken->getKey());

    foreach ($credentials as $credential) {
        expect(PersonalAccessToken::findToken($credential))->toBeNull();
    }

    $primary = AuditLog::query()->where('event', $primaryEvent)->sole();
    $entry = AuditLog::query()->where('event', 'auth.api_tokens_revoked')->sole();

    expect($primary->user_id)->toBe($actor->getKey())
        ->and($entry->user_id)->toBe($actor->getKey())
        ->and($entry->auditable_type)->toBe($owner->getMorphClass())
        ->and($entry->auditable_id)->toBe($owner->getKey())
        ->and($entry->properties)->toHaveCount(2)
        ->and($entry->properties['reason'])->toBe($reason)
        ->and($entry->properties['revoked_count'])->toBe($count)
        ->and($entry->ip_address)->toBeNull()
        ->and($entry->user_agent)->toBeNull();

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_revoked']);

    if ($reason === 'account_deactivated') {
        $this->patch(route('users.status.update', $owner), ['is_active' => false])
            ->assertRedirect(route('users.index'));
        $this->patch(route('users.status.update', $owner), ['is_active' => true])
            ->assertRedirect(route('users.index'));

        expect($owner->fresh()->isActive())->toBeTrue()
            ->and($owner->tokens()->count())->toBe(0)
            ->and(AuditLog::query()->where('event', 'auth.api_tokens_revoked')->sole()->id)->toBe($entry->id);
    }
})->with('bulk audit operations')->with([
    'one token' => [1],
    'three tokens including an expired row' => [3],
]);

it('preserves the primary audit event without a revocation event when no tokens exist', function (
    string $reason,
    string $primaryEvent
): void {
    $owner = bulkAuditAccount();

    if ($reason === 'password_changed') {
        $this->actingAs($owner)->put(route('profile.password.update'), bulkAuditPasswordPayload())
            ->assertRedirect(route('profile.edit'))->assertSessionHas('password_success');
    } else {
        $this->actingAs(bulkAuditAccount(User::ROLE_ADMIN))
            ->patch(route('users.status.update', $owner), ['is_active' => false])
            ->assertRedirect(route('users.index'))->assertSessionHas('success');
    }

    $this->assertDatabaseHas('audit_logs', ['event' => $primaryEvent, 'auditable_id' => $owner->id]);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_tokens_revoked']);
})->with('bulk audit operations');

it('restores both tokens and account state if the bulk audit write fails', function (
    string $reason,
    string $primaryEvent,
    bool $cancel
): void {
    config(['session.driver' => 'database', 'session.connection' => config('database.default')]);

    $owner = bulkAuditAccount();
    $admin = bulkAuditAccount(User::ROLE_ADMIN);
    $original = $owner->fresh();
    $first = $owner->createToken('first', ['read']);
    $second = $owner->createToken('second', []);
    $unrelated = $admin->createToken('unrelated', ['read']);
    $sessionId = Str::random(40);

    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $owner->id,
        'payload' => base64_encode('{}'),
        'last_activity' => now()->timestamp,
    ]);

    $observed = false;
    $listener = function (AuditLog $entry) use ($owner, $sessionId, $primaryEvent, $cancel, &$observed): bool {
        if ($entry->event !== 'auth.api_tokens_revoked') {
            return true;
        }

        $observed = $owner->tokens()->doesntExist()
            && DB::table('sessions')->where('id', $sessionId)->doesntExist()
            && AuditLog::query()->where('event', $primaryEvent)->where('auditable_id', $owner->id)->exists();

        if ($cancel) {
            return false;
        }

        throw new RuntimeException('Simulated account-wide revocation audit failure.');
    };

    if ($cancel) {
        AuditLog::creating($listener);
    } else {
        AuditLog::created($listener);
    }

    $response = $reason === 'password_changed'
        ? $this->actingAs($owner)->put(route('profile.password.update'), bulkAuditPasswordPayload())
        : $this->actingAs($admin)->patch(route('users.status.update', $owner), ['is_active' => false]);

    expect($observed)->toBeTrue();
    $response->assertStatus(500)->assertSessionMissing('success')->assertSessionMissing('password_success');

    $owner->refresh();
    expect($owner->isActive())->toBeTrue()
        ->and($owner->password)->toBe($original->password)
        ->and($owner->auth_version)->toBe($original->auth_version)
        ->and($owner->getRememberToken())->toBe($original->getRememberToken())
        ->and($owner->tokens()->count())->toBe(2);

    foreach ([$first, $second, $unrelated] as $issued) {
        expect(PersonalAccessToken::findToken($issued->plainTextToken)?->getKey())
            ->toBe($issued->accessToken->getKey());
    }

    $this->assertDatabaseHas('sessions', ['id' => $sessionId, 'user_id' => $owner->id]);
    $this->assertDatabaseMissing('audit_logs', ['event' => $primaryEvent]);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_tokens_revoked']);
})->with('bulk audit operations')->with([
    'cancelled insert' => [true],
    'exception after insert' => [false],
]);

it('preserves tokens without a bulk event after a rejected password change', function (): void {
    $owner = bulkAuditAccount();
    $token = $owner->createToken('existing', ['read']);

    $this->actingAs($owner)->put(route('profile.password.update'), [
        ...bulkAuditPasswordPayload(),
        'current_password' => 'IncorrectPassword123!',
    ])->assertSessionHasErrorsIn('updatePassword', ['current_password']);

    expect($owner->tokens()->sole()->id)->toBe($token->accessToken->id);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_tokens_revoked']);
});

it('does not claim account-wide revocation for rejected or unchanged status requests', function (
    string $scenario
): void {
    $actor = bulkAuditAccount($scenario === 'staff' ? User::ROLE_STAFF : User::ROLE_ADMIN);
    $owner = $scenario === 'self' ? $actor : bulkAuditAccount();
    $token = $owner->createToken('existing', ['read']);

    $response = $this->actingAs($actor)->patch(route('users.status.update', $owner), [
        'is_active' => $scenario === 'unchanged',
    ]);

    match ($scenario) {
        'staff' => $response->assertForbidden(),
        'self' => $response->assertSessionHasErrors('is_active'),
        'unchanged' => $response->assertRedirect(route('users.index')),
    };

    expect($owner->fresh()->isActive())->toBeTrue()
        ->and($owner->tokens()->sole()->id)->toBe($token->accessToken->id);

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_tokens_revoked']);
})->with(['staff', 'self', 'unchanged']);

it('does not report a revocation on reactivation', function (): void {
    $owner = bulkAuditAccount(User::ROLE_STAFF, false);

    $this->actingAs(bulkAuditAccount(User::ROLE_ADMIN))
        ->patch(route('users.status.update', $owner), ['is_active' => true])
        ->assertRedirect(route('users.index'));

    expect($owner->fresh()->isActive())->toBeTrue()
        ->and($owner->tokens()->count())->toBe(0);

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_tokens_revoked']);
});
