<?php

use App\Models\Subject;
use App\Models\User;

beforeEach(function () {
    $this->actingAsGuest();
});

function subjectApiToken(User $user, array $abilities = ['read']): string
{
    return $user->createToken(
        'subject-api-test',
        $abilities,
        now()->addDays(7)
    )->plainTextToken;
}

it('requires an authenticated API token', function () {
    $this->getJson('/api/v1/subjects')
        ->assertUnauthorized();
});

it('allows active staff to list subjects', function () {
    $user = User::factory()->create();

    Subject::factory()->create([
        'name' => 'Computer Science',
        'code' => 'API-ICT',
    ]);

    $this->withToken(subjectApiToken($user))
        ->getJson('/api/v1/subjects')
        ->assertOk()
        ->assertJsonPath('data.0.code', 'API-ICT');
});

it('returns only approved subject fields', function () {
    $user = User::factory()->create();

    Subject::factory()->create();

    $response = $this->withToken(subjectApiToken($user))
        ->getJson('/api/v1/subjects');

    $response->assertOk();

    expect(array_keys($response->json('data.0')))->toBe([
        'id',
        'name',
        'code',
        'status',
    ]);
});

it('rejects tokens without read permission', function () {
    $user = User::factory()->create();

    $this->withToken(subjectApiToken($user, ['other']))
        ->getJson('/api/v1/subjects')
        ->assertForbidden();
});

it('rejects inactive users', function () {
    $user = User::factory()->create([
        'is_active' => false,
    ]);

    $this->withToken(subjectApiToken($user))
        ->getJson('/api/v1/subjects')
        ->assertForbidden();
});

it('excludes archived subjects', function () {
    $user = User::factory()->create();

    Subject::factory()->create([
        'code' => 'ACTIVE-SUBJECT',
    ]);

    $archived = Subject::factory()->create([
        'code' => 'ARCHIVED-SUBJECT',
    ]);

    $archived->delete();

    $this->withToken(subjectApiToken($user))
        ->getJson('/api/v1/subjects')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', 'ACTIVE-SUBJECT');
});

it('filters subjects by code', function () {
    $user = User::factory()->create();

    Subject::factory()->create([
        'code' => 'FIND-ICT',
    ]);

    Subject::factory()->create([
        'code' => 'OTHER-ICT',
    ]);

    $this->withToken(subjectApiToken($user))
        ->getJson('/api/v1/subjects?search=FIND-ICT')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', 'FIND-ICT');
});

it('validates pagination limits', function () {
    $user = User::factory()->create();

    $this->withToken(subjectApiToken($user))
        ->getJson('/api/v1/subjects?per_page=101')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page']);
});
