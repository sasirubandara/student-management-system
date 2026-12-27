<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function (): void {
    $this->actingAsGuest('web');
    $this->freezeSecond();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.41']);
});

function assertRejectedApiLogin(string $email = 'missing@example.test', string $password = 'WrongPassword123!'): void
{
    test()->postJson('/api/v1/auth/token', [
        'email' => $email,
        'password' => $password,
    ])->assertUnprocessable()->assertExactJson([
        'message' => 'The provided credentials are invalid.',
        'errors' => ['email' => ['The provided credentials are invalid.']],
    ]);
}

function apiLoginFailureCount(): int
{
    return AuditLog::query()->where('event', 'auth.api_login_failed')->count();
}

it('records one anonymous API credential rejection without exposing account eligibility', function (
    string $scenario
): void {
    $user = User::factory()->create([
        'role' => $scenario === 'unsupported' ? 'visitor' : User::ROLE_STAFF,
        'is_active' => $scenario !== 'inactive',
        'password' => Hash::make('OriginalPassword123!'),
    ]);
    $existing = $user->createToken('existing', ['read']);
    $this->withHeader('User-Agent', 'SyntheticApiLoginClient');

    assertRejectedApiLogin(
        $scenario === 'unknown' ? 'missing@example.test' : $user->email,
        $scenario === 'wrong' ? 'WrongPassword123!' : 'OriginalPassword123!'
    );

    $this->assertGuest('web');
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_issued']);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login_failed']);
    expect($user->tokens()->sole()->id)->toBe($existing->accessToken->id);

    $entry = AuditLog::query()->where('event', 'auth.api_login_failed')->sole();

    expect($entry->user_id)->toBeNull()
        ->and($entry->auditable_type)->toBeNull()
        ->and($entry->auditable_id)->toBeNull()
        ->and($entry->properties)->toBe([])
        ->and($entry->ip_address)->toBeNull()
        ->and($entry->user_agent)->toBeNull();
})->with(['unknown', 'wrong', 'inactive', 'unsupported']);

it('never attributes rejected API credentials to the current web user', function (): void {
    $actor = User::factory()->create();
    $this->actingAs($actor, 'web');

    assertRejectedApiLogin();

    $this->assertAuthenticatedAs($actor, 'web');
    $this->assertDatabaseHas('audit_logs', [
        'event' => 'auth.api_login_failed',
        'user_id' => null,
        'auditable_id' => null,
        'auditable_type' => null,
    ]);
});

it('records a locked account rejection after rolling back the issuance transaction', function (): void {
    $user = User::factory()->create(['password' => Hash::make('OriginalPassword123!')]);
    $changed = false;
    $initialDepth = DB::transactionLevel();
    $auditDepth = null;

    User::retrieved(function (User $candidate) use ($user, &$changed): void {
        if (! $changed && $candidate->is($user)) {
            $changed = true;
            DB::table('users')->where('id', $user->id)->increment('auth_version');
        }
    });

    AuditLog::creating(function (AuditLog $entry) use (&$auditDepth): void {
        if ($entry->event === 'auth.api_login_failed') {
            $auditDepth = DB::transactionLevel();
        }
    });

    assertRejectedApiLogin($user->email, 'OriginalPassword123!');

    expect($changed)->toBeTrue()
        ->and($auditDepth)->toBe($initialDepth)
        ->and(apiLoginFailureCount())->toBe(1)
        ->and($user->tokens()->count())->toBe(0);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_issued']);
});

it('uses a fixed 60 second API audit window across account identifiers', function (): void {
    assertRejectedApiLogin('first@example.test');
    $this->travel(59)->seconds();
    assertRejectedApiLogin('second@example.test');
    expect(apiLoginFailureCount())->toBe(1);

    $this->travel(1)->second();
    assertRejectedApiLogin('third@example.test');
    expect(apiLoginFailureCount())->toBe(2);
});

it('keeps API rejection windows independent by source address', function (): void {
    assertRejectedApiLogin();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.42']);
    assertRejectedApiLogin();
    expect(apiLoginFailureCount())->toBe(2);
});

it('keeps web and API failure audit windows separate in either order', function (bool $apiFirst): void {
    foreach ([$apiFirst, ! $apiFirst, $apiFirst, ! $apiFirst] as $api) {
        if ($api) {
            assertRejectedApiLogin();
        } else {
            $this->from(route('login'))->post(route('login.store'), [
                'email' => 'missing@example.test',
                'password' => 'WrongPassword123!',
            ])->assertRedirect(route('login'))->assertSessionHasErrors('email');
        }
    }

    expect(AuditLog::query()->where('event', 'auth.login_failed')->count())->toBe(1)
        ->and(apiLoginFailureCount())->toBe(1);
})->with(['API first' => [true], 'web first' => [false]]);

it('preserves API rejection and suppresses retries during audit infrastructure failures', function (
    string $mode
): void {
    $writes = 0;

    AuditLog::creating(function (AuditLog $entry) use (&$writes, $mode): bool {
        if ($entry->event !== 'auth.api_login_failed') {
            return true;
        }

        $writes++;

        if ($mode === 'cancel') {
            return false;
        }

        throw new RuntimeException('Synthetic private API audit failure');
    });

    Log::spy();

    if ($mode === 'diagnostics') {
        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('Diagnostic unavailable'));
    }

    assertRejectedApiLogin();
    assertRejectedApiLogin();

    expect($writes)->toBe(1)->and(apiLoginFailureCount())->toBe(0);

    if ($mode !== 'diagnostics') {
        Log::shouldHaveReceived('warning')->once()->with('Unable to record an API authentication event.');
    }
})->with(['cancel', 'exception', 'diagnostics']);

it('preserves the generic response when the API audit cache claim fails', function (): void {
    // Resolve the route limiter against its real store before simulating an audit cache outage.
    app(RateLimiter::class);
    $claimed = false;
    Cache::shouldReceive('add')
        ->once()
        ->andReturnUsing(function (string $key, mixed $value, int $ttl) use (&$claimed): void {
            $claimed = $ttl === 60 && ! str_contains($key, '192.0.2.41') && ! str_contains($key, 'missing@');

            throw new RuntimeException('Synthetic API audit cache failure');
        });

    assertRejectedApiLogin();

    expect($claimed)->toBeTrue()->and(apiLoginFailureCount())->toBe(0);
});

it('does not audit malformed token requests as credential rejections', function (array $payload): void {
    $this->postJson('/api/v1/auth/token', $payload)->assertUnprocessable()->assertJsonMissingPath('access_token');
    expect(apiLoginFailureCount())->toBe(0);
})->with([
    'invalid email' => [['email' => 'invalid', 'password' => 'WrongPassword123!']],
    'missing password' => [['email' => 'missing@example.test']],
]);

it('does not record an API login failure for a request rejected by throttling', function (): void {
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/v1/auth/token', [])->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/token', [
        'email' => 'missing@example.test',
        'password' => 'WrongPassword123!',
    ])->assertStatus(429)->assertHeader('Retry-After');

    expect(apiLoginFailureCount())->toBe(0);
});

it('does not classify a successful issuance as a rejected API login', function (): void {
    $user = User::factory()->create(['password' => Hash::make('OriginalPassword123!')]);

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])->assertCreated();

    expect(apiLoginFailureCount())->toBe(0);
    $this->assertDatabaseHas('audit_logs', ['event' => 'auth.api_token_issued', 'user_id' => $user->id]);
});

it('does not classify an unrelated token creation validation error as invalid credentials', function (): void {
    $user = User::factory()->create(['password' => Hash::make('OriginalPassword123!')]);

    PersonalAccessToken::creating(static function (): void {
        throw ValidationException::withMessages(['token' => ['Synthetic token validation error.']]);
    });

    $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])->assertUnprocessable()->assertJsonValidationErrors(['token']);

    expect(apiLoginFailureCount())->toBe(0);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.api_token_issued']);
});

it('does not treat an invalid bearer token as a failed credential exchange', function (): void {
    $this->withToken('invalid-test-token')->getJson('/api/v1/auth/me')->assertUnauthorized();
    expect(apiLoginFailureCount())->toBe(0);
});
