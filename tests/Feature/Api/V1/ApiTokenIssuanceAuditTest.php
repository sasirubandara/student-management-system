<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\ApiTokenService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

function tokenIssuanceAuditUser(array $attributes = []): User
{
    return User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('OriginalPassword123!'),
        ...$attributes,
    ]);
}

it('records one minimal issuance event for the verified API account', function (string $role): void {
    $user = tokenIssuanceAuditUser(['role' => $role]);
    $this->actingAsGuest('web');

    $response = $this->withHeader('User-Agent', 'SyntheticIssuanceClient')
        ->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'OriginalPassword123!',
        ])->assertCreated()->assertJsonPath('token_type', 'Bearer');

    $this->assertGuest('web');
    $token = PersonalAccessToken::findToken($response->json('access_token'));

    expect($token)->toBeInstanceOf(PersonalAccessToken::class)
        ->and($token->tokenable_id)->toBe($user->getKey())
        ->and($token->abilities)->toBe(['read']);

    $entry = AuditLog::query()->where('event', 'auth.api_token_issued')->sole();

    expect($entry->user_id)->toBe($user->getKey())
        ->and($entry->auditable_type)->toBe($user->getMorphClass())
        ->and($entry->auditable_id)->toBe($user->getKey())
        ->and($entry->properties)->toBe([])
        ->and($entry->ip_address)->toBeNull()
        ->and($entry->user_agent)->toBeNull();

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_succeeded']);
})->with([
    'administrator' => [User::ROLE_ADMIN],
    'staff' => [User::ROLE_STAFF],
]);

it('attributes service issuance independently of the current web actor', function (): void {
    $actor = tokenIssuanceAuditUser(['role' => User::ROLE_ADMIN]);
    $owner = tokenIssuanceAuditUser();
    $this->actingAs($actor);

    app(ApiTokenService::class)->issue($owner->email, 'OriginalPassword123!');

    $this->assertAuthenticatedAs($actor, 'web');
    $entry = AuditLog::query()->where('event', 'auth.api_token_issued')->sole();

    expect($entry->user_id)->toBe($owner->getKey())
        ->and($entry->auditable_id)->toBe($owner->getKey())
        ->and($actor->tokens()->count())->toBe(0);
});

it('records separate issuance events without suppressing legitimate repeat requests', function (): void {
    $user = tokenIssuanceAuditUser();
    $this->actingAsGuest('web');

    foreach ([1, 2] as $count) {
        $this->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'OriginalPassword123!',
        ])->assertCreated();

        expect($user->tokens()->count())->toBe($count)
            ->and(AuditLog::query()->where('event', 'auth.api_token_issued')
                ->where('user_id', $user->getKey())->count())->toBe($count);
    }
});

it('rolls back only the new token when issuance auditing fails', function (bool $cancel): void {
    config(['app.debug' => false]);
    $this->actingAsGuest('web');
    $user = tokenIssuanceAuditUser();
    $other = tokenIssuanceAuditUser();
    $original = $user->createToken('existing', ['read']);
    $unrelated = $other->createToken('unrelated', ['read']);
    $observed = false;

    $listener = function (AuditLog $entry) use ($user, $cancel, &$observed): bool {
        if ($entry->event !== 'auth.api_token_issued') {
            return true;
        }

        $observed = $user->tokens()->count() === 2;

        if ($cancel) {
            return false;
        }

        throw new RuntimeException('Synthetic private issuance audit error');
    };

    if ($cancel) {
        AuditLog::creating($listener);
    } else {
        AuditLog::created($listener);
    }

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ]);

    expect($observed)->toBeTrue();

    $response->assertStatus(500)
        ->assertJsonMissingPath('access_token')
        ->assertJsonMissingPath('token_type')
        ->assertJsonMissingPath('expires_at')
        ->assertDontSee('Synthetic private issuance audit error');

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_issued']);

    expect($user->tokens()->sole()->getKey())->toBe($original->accessToken->getKey())
        ->and($other->tokens()->sole()->getKey())->toBe($unrelated->accessToken->getKey())
        ->and(PersonalAccessToken::findToken($original->plainTextToken))->not->toBeNull()
        ->and(PersonalAccessToken::findToken($unrelated->plainTextToken))->not->toBeNull();
})->with([
    'cancelled audit insert' => [true],
    'exception after audit insertion' => [false],
]);

it('does not return a bearer credential when token persistence is cancelled', function (): void {
    $user = tokenIssuanceAuditUser();
    $this->actingAsGuest('web');
    $cancelled = false;

    PersonalAccessToken::creating(function (PersonalAccessToken $token) use ($user, &$cancelled): bool {
        if ($token->tokenable_id === $user->getKey()) {
            $cancelled = true;

            return false;
        }

        return true;
    });

    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ]);

    expect($cancelled)->toBeTrue();
    $response->assertStatus(500)->assertJsonMissingPath('access_token');
    expect($user->tokens()->count())->toBe(0);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_issued']);
});

it('does not record issuance for rejected credentials', function (array $attributes, string $password): void {
    $user = tokenIssuanceAuditUser($attributes);
    $this->actingAsGuest('web');

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => $password,
    ])->assertUnprocessable()->assertJsonMissingPath('access_token');

    expect($user->tokens()->count())->toBe(0);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_issued']);
})->with([
    'incorrect password' => [[], 'WrongPassword123!'],
    'inactive account' => [['is_active' => false], 'OriginalPassword123!'],
    'unsupported role' => [['role' => 'visitor'], 'OriginalPassword123!'],
]);

it('does not audit issuance when the locked account security version has changed', function (): void {
    $user = tokenIssuanceAuditUser();
    $this->actingAsGuest('web');
    $changed = false;

    User::retrieved(function (User $candidate) use ($user, &$changed): void {
        if (! $changed && $candidate->is($user)) {
            $changed = true;
            DB::table('users')->where('id', $user->getKey())->increment('auth_version');
        }
    });

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])->assertUnprocessable()->assertJsonMissingPath('access_token');

    expect($changed)->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_issued']);
});

it('rejects issuance if the new token row disappears before the audit write', function (): void {
    $user = tokenIssuanceAuditUser();
    $existing = $user->createToken('existing', ['read']);
    $this->actingAsGuest('web');
    $removed = false;
    $auditAttempted = false;

    PersonalAccessToken::created(function (PersonalAccessToken $token) use ($user, &$removed): void {
        if ($token->tokenable_id === $user->getKey()) {
            $removed = DB::table('personal_access_tokens')->where('id', $token->getKey())->delete() === 1;
        }
    });

    AuditLog::creating(function (AuditLog $entry) use (&$auditAttempted): void {
        if ($entry->event === 'auth.api_token_issued') {
            $auditAttempted = true;
        }
    });

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])->assertStatus(500)->assertJsonMissingPath('access_token');

    expect($removed)->toBeTrue()
        ->and($auditAttempted)->toBeFalse()
        ->and($user->tokens()->sole()->getKey())->toBe($existing->accessToken->getKey());

    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_issued']);
});
