<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function (): void {
    $this->actingAsGuest('web');
});

it('audits only the authenticated token owner and preserves other credentials', function (
    string $role,
    array $abilities
): void {
    $owner = User::factory()->create(['role' => $role, 'is_active' => true]);
    $other = User::factory()->create();
    $current = $owner->createToken('current', $abilities, now()->addDay());
    $sibling = $owner->createToken('sibling', ['read']);
    $unrelated = $other->createToken('unrelated', ['read']);

    $this->withHeader('User-Agent', 'SyntheticRevocationClient')
        ->withToken($current->plainTextToken)
        ->postJson('/api/v1/auth/logout', [
            'token_id' => $sibling->accessToken->getKey(),
            'user_id' => $other->getKey(),
        ])
        ->assertOk()
        ->assertExactJson(['message' => 'API token revoked successfully.']);

    expect(PersonalAccessToken::findToken($current->plainTextToken))->toBeNull()
        ->and($owner->tokens()->sole()->getKey())->toBe($sibling->accessToken->getKey())
        ->and($other->tokens()->sole()->getKey())->toBe($unrelated->accessToken->getKey());

    $entry = AuditLog::query()->where('event', 'auth.api_token_revoked')->sole();

    expect($entry->user_id)->toBe($owner->getKey())
        ->and($entry->auditable_type)->toBe($owner->getMorphClass())
        ->and($entry->auditable_id)->toBe($owner->getKey())
        ->and($entry->properties)->toBe([])
        ->and($entry->ip_address)->toBeNull()
        ->and($entry->user_agent)->toBeNull();

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.logged_out']);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_tokens_revoked']);

    foreach ([$sibling, $unrelated] as $remaining) {
        Auth::guard('sanctum')->forgetUser();
        $this->withToken($remaining->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $remaining->accessToken->tokenable_id);
    }
})->with([
    'administrator' => [User::ROLE_ADMIN, ['read']],
    'staff' => [User::ROLE_STAFF, ['read']],
    'no directory abilities' => [User::ROLE_STAFF, []],
]);

it('records a single revocation when a revoked bearer token is presented again', function (): void {
    $owner = User::factory()->create();
    $token = $owner->createToken('current', ['read']);

    $this->withToken($token->plainTextToken)->postJson('/api/v1/auth/logout')->assertOk();

    Auth::guard('sanctum')->forgetUser();
    $this->withToken($token->plainTextToken)->postJson('/api/v1/auth/logout')->assertUnauthorized();

    expect($owner->tokens()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'auth.api_token_revoked')->count())->toBe(1);
});

it('rolls back current token revocation when the audit write fails', function (bool $cancel): void {
    config(['app.debug' => false]);
    $owner = User::factory()->create();
    $token = $owner->createToken('current', ['read']);
    $sibling = $owner->createToken('sibling', ['read']);
    $deletedBeforeAudit = false;

    $listener = function (AuditLog $entry) use ($token, $cancel, &$deletedBeforeAudit): bool {
        if ($entry->event !== 'auth.api_token_revoked') {
            return true;
        }

        $deletedBeforeAudit = PersonalAccessToken::query()
            ->whereKey($token->accessToken->getKey())
            ->doesntExist();

        if ($cancel) {
            return false;
        }

        throw new RuntimeException('Synthetic private revocation audit failure');
    };

    if ($cancel) {
        AuditLog::creating($listener);
    } else {
        AuditLog::created($listener);
    }

    $response = $this->withToken($token->plainTextToken)->postJson('/api/v1/auth/logout');

    expect($deletedBeforeAudit)->toBeTrue();
    $response->assertStatus(500)
        ->assertDontSee('API token revoked successfully.')
        ->assertDontSee('Synthetic private revocation audit failure')
        ->assertDontSee($token->plainTextToken);

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_revoked']);

    foreach ([$token, $sibling] as $remaining) {
        Auth::guard('sanctum')->forgetUser();
        $this->withToken($remaining->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $owner->getKey());
    }
})->with([
    'cancelled audit insert' => [true],
    'exception after audit insertion' => [false],
]);

it('does not report revocation when the token deletion fails', function (bool $cancel): void {
    $owner = User::factory()->create();
    $token = $owner->createToken('current', ['read']);
    $attempted = false;

    $listener = function (PersonalAccessToken $record) use ($token, $cancel, &$attempted): bool {
        if (! $record->is($token->accessToken)) {
            return true;
        }

        $attempted = true;

        if ($cancel) {
            return false;
        }

        throw new RuntimeException('Simulated post-delete failure.');
    };

    if ($cancel) {
        PersonalAccessToken::deleting($listener);
    } else {
        PersonalAccessToken::deleted($listener);
    }

    $response = $this->withToken($token->plainTextToken)->postJson('/api/v1/auth/logout');

    expect($attempted)->toBeTrue()
        ->and(PersonalAccessToken::findToken($token->plainTextToken))->not->toBeNull();

    $response->assertStatus(500)->assertDontSee('API token revoked successfully.');
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_revoked']);
})->with([
    'cancelled delete' => [true],
    'exception after deletion' => [false],
]);

it('rechecks the persisted token owner after authentication before deleting', function (bool $missing): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $token = $owner->createToken('current', ['read']);
    $id = $token->accessToken->getKey();

    // Simulate a change between guard resolution and the controller using a real token row.
    $this->withToken($token->plainTextToken)->getJson('/api/v1/auth/me')->assertOk();
    expect(Auth::guard('sanctum')->user()->currentAccessToken()->getKey())->toBe($id);

    if ($missing) {
        PersonalAccessToken::query()->whereKey($id)->delete();
    } else {
        PersonalAccessToken::query()->whereKey($id)->update(['tokenable_id' => $other->getKey()]);
    }

    // Deliberately retain the guard's original identity for this interleaving.
    $this->withToken($token->plainTextToken)->postJson('/api/v1/auth/logout')->assertUnauthorized();

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_revoked']);

    if (! $missing) {
        expect($other->tokens()->whereKey($id)->exists())->toBeTrue();
    }
})->with([
    'already removed' => [true],
    'ownership changed' => [false],
]);

it('does not record token revocation for unauthenticated logout', function (): void {
    $this->postJson('/api/v1/auth/logout')->assertUnauthorized();

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_revoked']);
});

it('does not delete or audit tokens rejected by API middleware', function (
    bool $expired,
    bool $active,
    string $role,
    int $status
): void {
    $owner = User::factory()->create(['role' => $role, 'is_active' => $active]);
    $expiry = $expired ? now()->subMinute() : now()->addDay();
    $token = $owner->createToken('rejected', ['read'], $expiry);

    $this->withToken($token->plainTextToken)->postJson('/api/v1/auth/logout')->assertStatus($status);

    expect($owner->tokens()->whereKey($token->accessToken->getKey())->exists())->toBeTrue();
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_revoked']);
})->with([
    'expired token' => [true, true, User::ROLE_STAFF, 401],
    'inactive account' => [false, false, User::ROLE_STAFF, 403],
    'unsupported account' => [false, true, 'visitor', 403],
]);

it('preserves a replacement credential under the same token ID after authentication', function (): void {
    $owner = User::factory()->create();
    $current = $owner->createToken('current', ['read']);
    $id = $current->accessToken->getKey();

    $this->withToken($current->plainTextToken)->getJson('/api/v1/auth/me')->assertOk();

    $replacement = hash('sha256', 'synthetic-replacement-credential');
    DB::table('personal_access_tokens')->where('id', $id)->update(['token' => $replacement]);

    $this->withToken($current->plainTextToken)->postJson('/api/v1/auth/logout')->assertUnauthorized();

    expect($owner->tokens()->whereKey($id)->value('token'))->toBe($replacement);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_revoked']);
});

it('rejects a deletion that leaves a persisted token and skips the audit write', function (): void {
    $owner = User::factory()->create();
    $current = $owner->createToken('current', ['read']);
    $restored = false;
    $auditAttempted = false;

    PersonalAccessToken::deleted(function (PersonalAccessToken $token) use ($current, &$restored): void {
        if ($token->getKey() === $current->accessToken->getKey()) {
            $restored = DB::table('personal_access_tokens')->insert($token->getAttributes());
        }
    });

    AuditLog::creating(function (AuditLog $entry) use (&$auditAttempted): void {
        if ($entry->event === 'auth.api_token_revoked') {
            $auditAttempted = true;
        }
    });

    $this->withToken($current->plainTextToken)->postJson('/api/v1/auth/logout')->assertStatus(500);

    expect($restored)->toBeTrue()
        ->and($auditAttempted)->toBeFalse()
        ->and(PersonalAccessToken::findToken($current->plainTextToken))->not->toBeNull();

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_revoked']);
});
