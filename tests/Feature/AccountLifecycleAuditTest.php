<?php

use App\Models\AuditLog;
use App\Models\User;

dataset('account audit transitions', [
    'deactivate' => ['users.status.update', 'user.status_updated', 'is_active', true, false],
    'reactivate' => ['users.status.update', 'user.status_updated', 'is_active', false, true],
    'promote' => ['users.role.update', 'user.role_updated', 'role', User::ROLE_STAFF, User::ROLE_ADMIN],
    'demote' => ['users.role.update', 'user.role_updated', 'role', User::ROLE_ADMIN, User::ROLE_STAFF],
]);

function accountAuditAdministrator(): User
{
    return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
}

it('records one attributed transition and ignores an identical repeat', function (
    string $route,
    string $event,
    string $field,
    bool|string $before,
    bool|string $after
): void {
    $actor = accountAuditAdministrator();
    $target = User::factory()->create([$field => $before]);
    $this->actingAs($actor);

    $this->patch(route($route, $target), [$field => $after])
        ->assertRedirect(route('users.index'))
        ->assertSessionHas('success');

    $target->refresh();
    expect($target->getAttribute($field))->toBe($after);

    $entry = AuditLog::query()->where('event', $event)->sole();

    expect($entry->user_id)->toBe($actor->getKey())
        ->and($entry->auditable_type)->toBe($target->getMorphClass())
        ->and($entry->auditable_id)->toBe($target->getKey())
        ->and($entry->properties)->toBe([
            'changes' => [$field => ['old' => $before, 'new' => $after]],
        ]);

    $version = $target->auth_version;
    $rememberToken = $target->getRememberToken();

    $this->patch(route($route, $target), [$field => $after])
        ->assertRedirect(route('users.index'));

    $target->refresh();
    expect($target->auth_version)->toBe($version)
        ->and($target->getRememberToken())->toBe($rememberToken)
        ->and(AuditLog::query()->where('event', $event)->sole()->getKey())->toBe($entry->getKey());
})->with('account audit transitions');

it('rejects a cancelled account write without recording a successful transition', function (
    string $route,
    string $event,
    string $field,
    bool|string $before,
    bool|string $after
): void {
    $actor = accountAuditAdministrator();
    $target = User::factory()->create([$field => $before])->refresh();
    $version = $target->auth_version;
    $rememberToken = $target->getRememberToken();
    $cancelled = false;

    User::updating(function (User $user) use ($target, $field, &$cancelled): bool {
        if ($user->is($target) && $user->isDirty($field)) {
            $cancelled = true;

            return false;
        }

        return true;
    });

    $response = $this->actingAs($actor)->patch(route($route, $target), [$field => $after]);

    expect($cancelled)->toBeTrue();
    $this->assertDatabaseMissing('audit_logs', ['event' => $event]);

    $target->refresh();
    expect($target->getAttribute($field))->toBe($before)
        ->and($target->auth_version)->toBe($version)
        ->and($target->getRememberToken())->toBe($rememberToken);

    $response->assertStatus(500)->assertSessionMissing('success');
})->with('account audit transitions');

it('rolls back account security state when a transition audit cannot complete', function (
    string $route,
    string $event,
    string $field,
    bool|string $before,
    bool|string $after,
    string $failure
): void {
    $actor = accountAuditAdministrator();
    $target = User::factory()->create([$field => $before])->refresh();
    $version = $target->auth_version;
    $rememberToken = $target->getRememberToken();
    $actorToken = $actor->createToken('actor', ['read'])->accessToken;
    $targetToken = $target->isActive() ? $target->createToken('target', ['read'])->accessToken : null;
    $observed = false;

    $observe = function (AuditLog $entry) use ($target, $field, $after, $event, &$observed): bool {
        if ($entry->event !== $event) {
            return true;
        }

        $observed = $target->fresh()->getAttribute($field) === $after;

        return false;
    };

    if ($failure === 'cancel') {
        AuditLog::creating($observe);
    } else {
        AuditLog::created(function (AuditLog $entry) use ($observe): void {
            if (! $observe($entry)) {
                throw new RuntimeException('Simulated account audit failure.');
            }
        });
    }

    $response = $this->actingAs($actor)->patch(route($route, $target), [$field => $after]);

    expect($observed)->toBeTrue();
    $target->refresh();

    expect($target->getAttribute($field))->toBe($before)
        ->and($target->auth_version)->toBe($version)
        ->and($target->getRememberToken())->toBe($rememberToken)
        ->and($actor->tokens()->whereKey($actorToken->getKey())->exists())->toBeTrue();

    if ($targetToken !== null) {
        expect($target->tokens()->whereKey($targetToken->getKey())->exists())->toBeTrue();
    }

    $this->assertDatabaseMissing('audit_logs', ['event' => $event]);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with('account audit transitions')->with([
    'cancelled insert' => ['cancel'],
    'exception after insert' => ['throw'],
]);

it('does not attribute a rejected account transition to an unauthorized staff user', function (
    string $route,
    string $event,
    string $field,
    bool|string $before,
    bool|string $after
): void {
    $staff = User::factory()->create(['role' => User::ROLE_STAFF]);
    $target = User::factory()->create([$field => $before]);

    $this->actingAs($staff)->patch(route($route, $target), [$field => $after])->assertForbidden();

    expect($target->fresh()->getAttribute($field))->toBe($before);
    $this->assertDatabaseMissing('audit_logs', ['event' => $event]);
})->with('account audit transitions');

it('preserves the last active administrator without a misleading success event', function (
    string $route,
    string $field,
    bool|string $value,
    string $event
): void {
    $actor = accountAuditAdministrator();

    $this->actingAs($actor)
        ->from(route('users.index'))
        ->patch(route($route, $actor), [$field => $value])
        ->assertSessionHasErrors($field);

    $actor->refresh();
    expect($actor->isAdmin())->toBeTrue()
        ->and($actor->isActive())->toBeTrue();

    $this->assertDatabaseMissing('audit_logs', ['event' => $event]);
})->with([
    'self deactivation' => ['users.status.update', 'is_active', false, 'user.status_updated'],
    'last administrator demotion' => ['users.role.update', 'role', User::ROLE_STAFF, 'user.role_updated'],
]);

it('retains the original actor on permitted administrator self-demotion', function (): void {
    $actor = accountAuditAdministrator();
    $other = accountAuditAdministrator();

    $this->actingAs($actor)
        ->patch(route('users.role.update', $actor), ['role' => User::ROLE_STAFF])
        ->assertRedirect(route('students.index'));

    $entry = AuditLog::query()->where('event', 'user.role_updated')->sole();

    expect($actor->fresh()->role)->toBe(User::ROLE_STAFF)
        ->and($other->fresh()->isAdmin())->toBeTrue()
        ->and($entry->user_id)->toBe($actor->getKey())
        ->and($entry->auditable_id)->toBe($actor->getKey())
        ->and($entry->properties)->toBe([
            'changes' => ['role' => ['old' => User::ROLE_ADMIN, 'new' => User::ROLE_STAFF]],
        ]);
});

it('rolls back deactivation when the authentication version write is cancelled', function (): void {
    $actor = accountAuditAdministrator();
    $target = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true])->refresh();
    $version = $target->auth_version;
    $rememberToken = $target->getRememberToken();
    $token = $target->createToken('cancelled-security-update', ['read'])->accessToken;
    $cancelled = false;

    User::updating(function (User $user) use ($target, &$cancelled): bool {
        if ($user->is($target) && $user->isDirty('auth_version')) {
            $cancelled = true;

            return false;
        }

        return true;
    });

    $this->actingAs($actor)
        ->patch(route('users.status.update', $target), ['is_active' => false])
        ->assertStatus(500)
        ->assertSessionMissing('success');

    $target->refresh();

    expect($cancelled)->toBeTrue()
        ->and($target->isActive())->toBeTrue()
        ->and($target->auth_version)->toBe($version)
        ->and($target->getRememberToken())->toBe($rememberToken)
        ->and($target->tokens()->whereKey($token->getKey())->exists())->toBeTrue();

    $this->assertDatabaseMissing('audit_logs', ['event' => 'user.status_updated']);
});
