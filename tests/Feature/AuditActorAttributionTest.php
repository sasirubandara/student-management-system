<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->ambient = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->owner = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($this->ambient, 'web');
    $this->logger = app(AuditLogger::class);
});

function invalidAuditIdentity(string $state, User $other): User
{
    if ($state === 'changed key') {
        $actor = User::factory()->create();
        $actor->setAttribute($actor->getKeyName(), $other->getKey());

        return $actor;
    }

    $actor = User::factory()->make();
    if ($state === 'borrowed key') {
        $actor->setAttribute($actor->getKeyName(), $other->getKey());
    }

    return $actor;
}

it('rejects unpersisted or reassigned audit identities before attempting an insert', function (
    string $source,
    string $state
): void {
    $invalid = invalidAuditIdentity($state, $this->owner);
    $before = AuditLog::query()->count();
    $attempted = false;
    AuditLog::creating(function () use (&$attempted): void {
        $attempted = true;
    });

    if ($source === 'guard') {
        Auth::guard('web')->setUser($invalid);
    }

    $operation = fn () => $source === 'guard'
        ? $this->logger->record('student.updated')
        : $this->logger->record('student.updated', actor: $invalid);

    expect($operation)->toThrow(RuntimeException::class)
        ->and($attempted)->toBeFalse()
        ->and(AuditLog::query()->count())->toBe($before);
})->with(['explicit', 'guard'])
    ->with(['unsaved', 'borrowed key', 'changed key']);

it('rejects invalid self-service and administrator identities before account auditing', function (
    string $operation,
    string $state
): void {
    $invalid = invalidAuditIdentity($state, $this->ambient);
    $attempted = false;
    AuditLog::creating(function () use (&$attempted): void {
        $attempted = true;
    });

    $record = fn () => match ($operation) {
        'password' => $this->logger->recordPasswordChange($invalid),
        'issue' => $this->logger->recordApiTokenIssued($invalid),
        'revoke' => $this->logger->recordApiTokenRevoked($invalid),
        'administrator' => $this->logger->recordDeactivationTokenRevocations($this->owner, $invalid, 2),
    };

    expect($record)->toThrow(RuntimeException::class)
        ->and($attempted)->toBeFalse();
})->with(['password', 'issue', 'revoke', 'administrator'])
    ->with(['borrowed key', 'changed key']);

it('keeps best-effort web session logging nonfatal without attributing a borrowed identity', function (
    string $operation
): void {
    $invalid = invalidAuditIdentity('borrowed key', $this->owner);
    $before = AuditLog::query()->count();

    if ($operation === 'login') {
        $this->logger->recordWebLogin($invalid);
    } else {
        $this->logger->recordWebLogout($invalid);
    }

    expect(AuditLog::query()->count())->toBe($before);
    $this->assertAuthenticatedAs($this->ambient, 'web');
})->with(['login', 'logout']);

it('records an explicit system event independently of the current guard and preserves its target', function (
    bool $authenticated
): void {
    if (! $authenticated) {
        $this->actingAsGuest('web');
    }

    $entry = $this->logger->recordSystem(
        'system.fixture_checked',
        $this->owner,
        ['count' => 2, 'nested' => ['password' => 'private-fixture', 'kept' => true]]
    );

    $stored = $entry->fresh();
    expect($stored->event)->toBe('system.fixture_checked')
        ->and($stored->user_id)->toBeNull()
        ->and($stored->auditable_type)->toBe($this->owner->getMorphClass())
        ->and($stored->auditable_id)->toBe($this->owner->id)
        ->and($stored->properties)->toEqual(['count' => 2, 'nested' => ['kept' => true]])
        ->and($stored->ip_address)->toBeNull()
        ->and($stored->user_agent)->toBeNull();

    if ($authenticated) {
        $this->assertAuthenticatedAs($this->ambient, 'web');
    } else {
        $this->assertGuest('web');
    }
})->with(['signed in' => [true], 'guest' => [false]]);

it('rolls back a system operation when its actorless audit insert is cancelled', function (): void {
    $attempted = false;
    AuditLog::creating(function (AuditLog $entry) use (&$attempted): bool {
        $attempted = $entry->user_id === null && $entry->event === 'system.fixture_checked';

        return false;
    });
    $before = AuditLog::query()->count();
    $level = DB::transactionLevel();

    $operation = function (): void {
        DB::transaction(function (): void {
            DB::table('users')->where('id', $this->owner->id)->update(['is_active' => false]);
            $this->logger->recordSystem('system.fixture_checked', $this->owner);
        });
    };

    expect($operation)->toThrow(RuntimeException::class)
        ->and($attempted)->toBeTrue()
        ->and($this->owner->fresh()->isActive())->toBeTrue()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(AuditLog::query()->count())->toBe($before);
});

it('resolves the current actor per call and never replaces an explicit requester with the guard', function (): void {
    $first = $this->logger->record('student.updated');
    $explicit = $this->logger->record('reports.export.generated', properties: [
        'report_type' => 'attendance',
        'format' => 'pdf',
    ], actor: $this->owner);

    $this->actingAs($this->owner, 'web');
    $second = $this->logger->record('student.updated');
    $this->actingAsGuest('web');
    $guest = $this->logger->record('system.fixture_checked');

    expect($first->fresh()->user_id)->toBe($this->ambient->id)
        ->and($explicit->fresh()->user_id)->toBe($this->owner->id)
        ->and($second->fresh()->user_id)->toBe($this->owner->id)
        ->and($guest->fresh()->user_id)->toBeNull();
});

it('attributes verified self-service events to the account independently of the web guard', function (
    string $operation,
    string $event
): void {
    match ($operation) {
        'password' => $this->logger->recordPasswordChange($this->owner),
        'issue' => $this->logger->recordApiTokenIssued($this->owner),
        'revoke' => $this->logger->recordApiTokenRevoked($this->owner),
        'revoke all' => $this->logger->recordPasswordTokenRevocations($this->owner, 2),
    };

    $entry = AuditLog::query()->where('event', $event)->sole();
    expect($entry->user_id)->toBe($this->owner->id)
        ->and($entry->auditable_id)->toBe($this->owner->id)
        ->and($entry->auditable_type)->toBe($this->owner->getMorphClass());
})->with([
    ['password', 'auth.password_changed'],
    ['issue', 'auth.api_token_issued'],
    ['revoke', 'auth.api_token_revoked'],
    ['revoke all', 'auth.api_tokens_revoked'],
]);

it('keeps the acting administrator distinct from the deactivated account and ambient user', function (): void {
    $administrator = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->owner->update(['is_active' => false]);
    $this->logger->recordDeactivationTokenRevocations($this->owner, $administrator, 2);

    $entry = AuditLog::query()->where('event', 'auth.api_tokens_revoked')->sole();
    expect($entry->user_id)->toBe($administrator->id)
        ->and($entry->auditable_id)->toBe($this->owner->id)
        ->and($entry->properties)->toEqual(['reason' => 'account_deactivated', 'revoked_count' => 2]);
});

it('attributes successful session events to the verified actor after a guard change', function (string $event): void {
    if ($event === 'auth.login_succeeded') {
        $this->logger->recordWebLogin($this->owner);
    } else {
        $this->logger->recordWebLogout($this->owner);
    }

    $entry = AuditLog::query()->where('event', $event)->sole();
    expect($entry->user_id)->toBe($this->owner->id)
        ->and($entry->auditable_id)->toBeNull();
})->with(['auth.login_succeeded', 'auth.logged_out']);

it('leaves rejected logins unattributed even with an authenticated web guard', function (string $channel): void {
    if ($channel === 'web') {
        $this->logger->recordFailedWebLogin('192.0.2.79');
    } else {
        $this->logger->recordFailedApiLogin('192.0.2.79');
    }

    $event = $channel === 'web' ? 'auth.login_failed' : 'auth.api_login_failed';
    $entry = AuditLog::query()->where('event', $event)->sole();
    expect($entry->user_id)->toBeNull()
        ->and($entry->auditable_type)->toBeNull()
        ->and($entry->auditable_id)->toBeNull()
        ->and($entry->properties)->toBe([]);
})->with(['web', 'api']);
