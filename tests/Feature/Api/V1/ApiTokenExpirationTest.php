<?php

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function (): void {
    $this->actingAsGuest('web');
    $this->freezeSecond();
});

it('enforces the absolute expiration of an API-issued bearer token', function (
    int $offset,
    int $status
) {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('SyntheticPassword123!'),
    ]);

    $expiresAt = now()->addDays(7);
    $response = $this->postJson('/api/v1/auth/token', [
        'email' => $user->email,
        'password' => 'SyntheticPassword123!',
    ])->assertCreated()->assertJsonPath('expires_at', $expiresAt->toIso8601String());

    $plain = $response->json('access_token');
    $token = $user->tokens()->sole();

    // Earlier use must not extend the seven-day lifetime.
    $this->travelTo($expiresAt->copy()->subMinute());
    $this->withToken($plain)->getJson('/api/v1/auth/me')->assertOk();
    $lastUse = $token->fresh()->getRawOriginal('last_used_at');

    $this->travelTo($expiresAt->copy()->addSeconds($offset));
    Auth::guard('sanctum')->forgetUser();

    $result = $this->withToken($plain)->getJson('/api/v1/auth/me');
    $result->assertStatus($status);

    $stored = $token->fresh();
    expect($stored)->not->toBeNull();
    expect($stored->expires_at->equalTo($expiresAt))->toBeTrue();

    if ($status === 401) {
        $result->assertJsonMissingPath('data');
        expect($stored->getRawOriginal('last_used_at'))->toBe($lastUse);
    } else {
        $result->assertJsonPath('data.id', $user->id);
    }
})->with([
    'one second before expiry' => [-1, 200],
    'exactly at expiry' => [0, 401],
    'one second after expiry' => [1, 401],
]);

it('rejects expired tokens on every other protected API route before pruning', function (
    string $method,
    string $endpoint
) {
    $user = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $expired = $user->createToken('expired', ['read'], now()->subSecond());
    $valid = $user->createToken('valid', ['read'], now()->addDay());

    $this->withToken($expired->plainTextToken)->json($method, $endpoint)
        ->assertUnauthorized()
        ->assertJsonMissingPath('data');

    expect($user->tokens()->count())->toBe(2);
    expect($expired->accessToken->fresh()->last_used_at)->toBeNull();

    Auth::guard('sanctum')->forgetUser();
    $this->withToken($valid->plainTextToken)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
})->with([
    'students' => ['GET', '/api/v1/students'],
    'teachers' => ['GET', '/api/v1/teachers'],
    'academic classes' => ['GET', '/api/v1/academic-classes'],
    'subjects' => ['GET', '/api/v1/subjects'],
    'logout' => ['POST', '/api/v1/auth/logout'],
]);

it('prunes only tokens expired for more than 24 hours and can run twice', function () {
    $owner = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $other = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

    $old = $owner->createToken('old', ['read'], now()->subHours(24)->subSecond());
    $boundary = $owner->createToken('boundary', ['read'], now()->subHours(24));
    $recent = $owner->createToken('recent', ['read'], now()->subMinute());
    $valid = $owner->createToken('valid', ['read'], now()->addDay());
    $unrelated = $other->createToken('unrelated', ['read'], now()->addDay());
    $undated = $other->createToken('undated', ['read']);

    $this->assertDatabaseCount('personal_access_tokens', 6);

    foreach ([1, 2] as $run) {
        $this->artisan('sanctum:prune-expired', ['--hours' => 24])->assertSuccessful();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $old->accessToken->id]);
        $this->assertDatabaseCount('personal_access_tokens', 5);

        foreach ([$boundary, $recent, $valid, $unrelated, $undated] as $retained) {
            expect(PersonalAccessToken::findToken($retained->plainTextToken)?->id)
                ->toBe($retained->accessToken->id);
        }
    }

    foreach ([$boundary, $recent] as $expired) {
        Auth::guard('sanctum')->forgetUser();
        $this->withToken($expired->plainTextToken)->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    foreach ([$valid, $unrelated] as $active) {
        Auth::guard('sanctum')->forgetUser();
        $this->withToken($active->plainTextToken)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $active->accessToken->tokenable_id);
    }
});

it('schedules exactly one daily Sanctum cleanup with 24 hours of retention', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'sanctum:prune-expired'));

    expect($events)->toHaveCount(1);

    $event = $events->first();
    expect($event->command)->toContain('sanctum:prune-expired --hours=24');
    expect($event->expression)->toBe('0 0 * * *');
});
