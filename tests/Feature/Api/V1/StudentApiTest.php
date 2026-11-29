<?php

use App\Models\Student;
use App\Models\User;

beforeEach(function () {
    $this->actingAsGuest();
});

function studentApiToken(User $user, array $abilities = ['read']): string
{
    return $user->createToken(
        'student-api-test',
        $abilities,
        now()->addDays(7)
    )->plainTextToken;
}

it('requires an authenticated API token', function () {
    $this->getJson('/api/v1/students')
        ->assertUnauthorized();
});

it('allows active staff to list students', function () {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    Student::factory()->create([
        'student_number' => 'API-001',
        'first_name' => 'Example',
        'last_name' => 'Student',
    ]);

    $token = studentApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/students')
        ->assertOk()
        ->assertJsonPath('data.0.student_number', 'API-001');
});

it('returns only approved student fields', function () {
    $user = User::factory()->create();

    Student::factory()->create([
        'email' => 'private@example.test',
        'phone' => '0771234567',
    ]);

    $token = studentApiToken($user);

    $response = $this->withToken($token)
        ->getJson('/api/v1/students');

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'student_number',
                    'first_name',
                    'last_name',
                    'status',
                    'enrollment_date',
                ],
            ],
            'links',
            'meta',
        ]);

    expect(array_keys($response->json('data.0')))->toBe([
        'id',
        'student_number',
        'first_name',
        'last_name',
        'status',
        'enrollment_date',
    ]);
});

it('rejects tokens without the read ability', function () {
    $user = User::factory()->create();

    $token = studentApiToken($user, ['other']);

    $this->withToken($token)
        ->getJson('/api/v1/students')
        ->assertForbidden();
});

it('prevents inactive accounts from listing students', function () {
    $user = User::factory()->create([
        'is_active' => false,
    ]);

    $token = studentApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/students')
        ->assertForbidden();
});

it('excludes archived students', function () {
    $user = User::factory()->create();

    Student::factory()->create([
        'student_number' => 'ACTIVE-001',
    ]);

    $archived = Student::factory()->create([
        'student_number' => 'ARCHIVED-001',
    ]);

    $archived->delete();

    $token = studentApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/students')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.student_number', 'ACTIVE-001');
});

it('validates pagination limits', function () {
    $user = User::factory()->create();

    $token = studentApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/students?per_page=1000')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page']);
});

it('filters students by student number', function () {
    $user = User::factory()->create();

    Student::factory()->create([
        'student_number' => 'FIND-001',
    ]);

    Student::factory()->create([
        'student_number' => 'OTHER-001',
    ]);

    $token = studentApiToken($user);

    $this->withToken($token)
        ->getJson('/api/v1/students?search=FIND-001')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.student_number', 'FIND-001');
});
