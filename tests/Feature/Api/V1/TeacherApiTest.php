<?php

use App\Models\Teacher;
use App\Models\User;

beforeEach(function () {
    $this->actingAsGuest();
});

function teacherApiToken(
    User $user,
    array $abilities = ['read']
): string {
    return $user->createToken(
        'teacher-api-test',
        $abilities,
        now()->addDays(7)
    )->plainTextToken;
}

it('requires an authenticated API token', function () {
    $this->getJson('/api/v1/teachers')
        ->assertUnauthorized();
});

it('allows active staff to list teachers', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    Teacher::factory()->create([
        'teacher_number' => 'API-T001',
        'first_name' => 'Example',
        'last_name' => 'Teacher',
    ]);

    $token = teacherApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/teachers')
        ->assertOk()
        ->assertJsonPath('data.0.teacher_number', 'API-T001');
});

it('returns only approved teacher fields', function () {
    $user = User::factory()->create();

    Teacher::factory()->create([
        'email' => 'private@example.test',
        'phone' => '0771234567',
    ]);

    $token = teacherApiToken($user);

    $response = $this->withToken($token)
        ->getJson('/api/v1/teachers');

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'teacher_number',
                    'first_name',
                    'last_name',
                    'status',
                ],
            ],
            'links',
            'meta',
        ]);

    expect(array_keys($response->json('data.0')))->toBe([
        'id',
        'teacher_number',
        'first_name',
        'last_name',
        'status',
    ]);
});

it('rejects tokens without the read ability', function () {
    $user = User::factory()->create();

    $token = teacherApiToken($user, ['other']);

    $this->withToken($token)
        ->getJson('/api/v1/teachers')
        ->assertForbidden();
});

it('prevents inactive accounts from listing teachers', function () {
    $user = User::factory()->create([
        'is_active' => false,
    ]);

    $token = teacherApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/teachers')
        ->assertForbidden();
});

it('excludes archived teachers', function () {
    $user = User::factory()->create();

    Teacher::factory()->create([
        'teacher_number' => 'ACTIVE-T001',
    ]);

    $archived = Teacher::factory()->create([
        'teacher_number' => 'ARCHIVED-T001',
    ]);

    $archived->delete();

    $token = teacherApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/teachers')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.teacher_number', 'ACTIVE-T001');
});

it('validates pagination limits', function () {
    $user = User::factory()->create();

    $token = teacherApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/teachers?per_page=1000')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page']);
});

it('filters teachers by teacher number', function () {
    $user = User::factory()->create();

    Teacher::factory()->create([
        'teacher_number' => 'FIND-T001',
    ]);

    Teacher::factory()->create([
        'teacher_number' => 'OTHER-T001',
    ]);

    $token = teacherApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/teachers?search=FIND-T001')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.teacher_number', 'FIND-T001');
});

it('filters teachers by employment status', function () {
    $user = User::factory()->create();

    Teacher::factory()->create([
        'teacher_number' => 'ACTIVE-101',
        'status' => Teacher::STATUS_ACTIVE,
    ]);

    Teacher::factory()->create([
        'teacher_number' => 'INACTIVE-101',
        'status' => Teacher::STATUS_INACTIVE,
    ]);

    $token = teacherApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/teachers?status=active')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.teacher_number', 'ACTIVE-101');
});
