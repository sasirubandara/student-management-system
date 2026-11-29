<?php

use App\Models\AcademicClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;

beforeEach(function (): void {
    $this->actingAsGuest();
});

it('requires the read ability for each academic directory', function (
    string $endpoint
) {
    $user = User::factory()->create();

    $token = $user->createToken(
        'integration-test',
        ['other'],
        now()->addDays(7)
    )->plainTextToken;

    $this->withToken($token)
        ->getJson($endpoint)
        ->assertForbidden();
})->with([
    'students' => ['/api/v1/students'],
    'teachers' => ['/api/v1/teachers'],
    'academic classes' => ['/api/v1/academic-classes'],
    'subjects' => ['/api/v1/subjects'],
]);

it('allows administrators with read tokens to access each directory', function (
    string $endpoint
) {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $token = $admin->createToken(
        'integration-test',
        ['read'],
        now()->addDays(7)
    )->plainTextToken;

    $this->withToken($token)
        ->getJson($endpoint)
        ->assertOk()
        ->assertJsonStructure([
            'data',
            'links',
            'meta',
        ]);
})->with([
    'students' => ['/api/v1/students'],
    'teachers' => ['/api/v1/teachers'],
    'academic classes' => ['/api/v1/academic-classes'],
    'subjects' => ['/api/v1/subjects'],
]);

it('enforces pagination consistently', function (
    string $endpoint,
    string $modelClass
) {
    $user = User::factory()->create();

    $modelClass::factory()->count(3)->create();

    $token = $user->createToken(
        'pagination-test',
        ['read'],
        now()->addDays(7)
    )->plainTextToken;

    $this->withToken($token)
        ->getJson($endpoint.'?per_page=2&page=1')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.per_page', 2);
})->with([
    'students' => ['/api/v1/students', Student::class],
    'teachers' => ['/api/v1/teachers', Teacher::class],
    'academic classes' => [
        '/api/v1/academic-classes',
        AcademicClass::class,
    ],
    'subjects' => ['/api/v1/subjects', Subject::class],
]);

it('does not expose academic write endpoints', function (
    string $endpoint
) {
    $user = User::factory()->create();

    $token = $user->createToken(
        'read-only-test',
        ['read'],
        now()->addDays(7)
    )->plainTextToken;

    $this->withToken($token)
        ->postJson($endpoint, [
            'name' => 'Unauthorized API Write',
        ])
        ->assertMethodNotAllowed();
})->with([
    'students' => ['/api/v1/students'],
    'teachers' => ['/api/v1/teachers'],
    'academic classes' => ['/api/v1/academic-classes'],
    'subjects' => ['/api/v1/subjects'],
]);
