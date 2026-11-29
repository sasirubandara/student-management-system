<?php

use App\Models\AcademicClass;
use App\Models\User;

beforeEach(function () {
    $this->actingAsGuest();
});

function academicClassApiToken(User $user, array $abilities = ['read']): string
{
    return $user->createToken(
        'academic-class-api-test',
        $abilities,
        now()->addDays(7)
    )->plainTextToken;
}

it('requires an authenticated token', function () {
    $this->getJson('/api/v1/academic-classes')
        ->assertUnauthorized();
});

it('allows active staff to list academic classes', function () {
    $user = User::factory()->create();

    AcademicClass::factory()->create([
        'code' => 'API-CLASS-001',
    ]);

    $this->withToken(academicClassApiToken($user))
        ->getJson('/api/v1/academic-classes')
        ->assertOk()
        ->assertJsonPath('data.0.code', 'API-CLASS-001');
});

it('returns only approved academic class fields', function () {
    $user = User::factory()->create();

    AcademicClass::factory()->create();

    $response = $this
        ->withToken(academicClassApiToken($user))
        ->getJson('/api/v1/academic-classes');

    $response->assertOk();

    expect(array_keys($response->json('data.0')))->toBe([
        'id',
        'name',
        'code',
        'grade_level',
        'academic_year',
        'status',
    ]);
});

it('rejects tokens without read permission', function () {
    $user = User::factory()->create();

    $this->withToken(academicClassApiToken($user, ['other']))
        ->getJson('/api/v1/academic-classes')
        ->assertForbidden();
});

it('prevents inactive users from listing academic classes', function () {
    $user = User::factory()->create([
        'is_active' => false,
    ]);

    $this->withToken(academicClassApiToken($user))
        ->getJson('/api/v1/academic-classes')
        ->assertForbidden();
});

it('excludes archived academic classes', function () {
    $user = User::factory()->create();

    AcademicClass::factory()->create([
        'code' => 'ACTIVE-CLASS',
    ]);

    $archived = AcademicClass::factory()->create([
        'code' => 'ARCHIVED-CLASS',
    ]);

    $archived->delete();

    $this->withToken(academicClassApiToken($user))
        ->getJson('/api/v1/academic-classes')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', 'ACTIVE-CLASS');
});

it('filters academic classes by academic year', function () {
    $user = User::factory()->create();

    AcademicClass::factory()->create([
        'code' => 'YEAR-2026',
        'academic_year' => 2026,
    ]);

    AcademicClass::factory()->create([
        'code' => 'YEAR-2027',
        'academic_year' => 2027,
    ]);

    $this->withToken(academicClassApiToken($user))
        ->getJson('/api/v1/academic-classes?academic_year=2026')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', 'YEAR-2026');
});

it('validates pagination limits', function () {
    $user = User::factory()->create();

    $this->withToken(academicClassApiToken($user))
        ->getJson('/api/v1/academic-classes?per_page=101')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['per_page']);
});
