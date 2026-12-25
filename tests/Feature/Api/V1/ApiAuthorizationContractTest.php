<?php

use App\Models\AcademicClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function (): void {
    $this->actingAsGuest('web');
});

$directories = [
    'students' => ['/api/v1/students', Student::class],
    'teachers' => ['/api/v1/teachers', Teacher::class],
    'academic classes' => ['/api/v1/academic-classes', AcademicClass::class],
    'subjects' => ['/api/v1/subjects', Subject::class],
];

it('denies directory access to an administrator with an empty ability list', function (
    string $endpoint,
    string $model
) {
    $model::factory()->create();
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $token = $admin->createToken('no-abilities', [], now()->addDay());

    $this->withToken($token->plainTextToken)->getJson($endpoint)
        ->assertForbidden()
        ->assertJsonMissingPath('data')
        ->assertJsonMissingPath('links')
        ->assertJsonMissingPath('meta');

    expect($admin->tokens()->sole()->abilities)->toBe([]);
})->with($directories);

it('honours a viewAny denial for the requested directory even with read access', function (
    string $endpoint,
    string $model
) {
    $model::factory()->create();
    $user = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $token = $user->createToken('policy-check', ['read'], now()->addDay());
    $checked = false;

    Gate::before(function (User $actor, string $ability, array $arguments) use (
        $user,
        $model,
        &$checked
    ): ?bool {
        if ($actor->is($user) && $ability === 'viewAny' && ($arguments[0] ?? null) === $model) {
            $checked = true;

            return false;
        }

        return null;
    });

    $this->withToken($token->plainTextToken)->getJson($endpoint)
        ->assertForbidden()
        ->assertJsonMissingPath('data')
        ->assertJsonMissingPath('links')
        ->assertJsonMissingPath('meta');

    expect($checked)->toBeTrue();
})->with($directories);

it('denies a previously issued read token after loss of an eligible role', function (
    string $endpoint,
    string $model
) {
    $model::factory()->create();
    $user = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $token = $user->createToken('role-check', ['read'], now()->addDay());

    $this->withToken($token->plainTextToken)->getJson($endpoint)->assertOk();

    $user->update(['role' => 'visitor']);
    Auth::guard('sanctum')->forgetUser();

    $this->withToken($token->plainTextToken)->getJson($endpoint)
        ->assertForbidden()
        ->assertExactJson(['message' => 'This account is inactive or unauthorized.']);
})->with($directories);

it('returns only approved values on every page even when extra fields are requested', function (
    string $endpoint,
    string $model,
    string $role
) {
    $fields = match ($model) {
        Student::class => ['id', 'student_number', 'first_name', 'last_name', 'status', 'enrollment_date'],
        Teacher::class => ['id', 'teacher_number', 'first_name', 'last_name', 'status'],
        AcademicClass::class => ['id', 'name', 'code', 'grade_level', 'academic_year', 'status'],
        Subject::class => ['id', 'name', 'code', 'status'],
    };

    $user = User::factory()->create(['role' => $role, 'is_active' => true]);
    $token = $user->createToken('directory-contract', ['read'], now()->addDay());
    $records = $model::factory()->count(3)->create();

    foreach ([1, 2] as $page) {
        Auth::guard('sanctum')->forgetUser();

        $query = http_build_query([
            'per_page' => 2,
            'page' => $page,
            'fields' => '*,email,phone,date_of_birth',
            'include' => 'user',
        ]);

        $response = $this->withToken($token->plainTextToken)
            ->getJson($endpoint.'?'.$query)
            ->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta'])
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.current_page', $page)
            ->assertJsonPath('meta.per_page', 2);

        $payload = $response->json();
        $this->assertEqualsCanonicalizing(['data', 'links', 'meta'], array_keys($payload));

        $expected = $records->forPage($page, 2)->values();
        expect($payload['data'])->toHaveCount($expected->count());

        foreach ($expected as $index => $record) {
            $row = $payload['data'][$index];
            $fresh = $record->fresh();

            $this->assertEqualsCanonicalizing($fields, array_keys($row));

            foreach ($fields as $field) {
                expect($row[$field])->toBe($fresh->getAttribute($field));
            }
        }
    }
})->with($directories)->with([
    'administrator' => [User::ROLE_ADMIN],
    'staff' => [User::ROLE_STAFF],
]);

it('allows identity lookup and current-token logout without directory abilities', function () {
    $user = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $limited = $user->createToken('no-abilities', [], now()->addDay());
    $other = $user->createToken('read-only', ['read'], now()->addDay());

    $this->withToken($limited->plainTextToken)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertExactJson(['data' => $user->only(['id', 'name', 'email', 'role'])]);

    Auth::guard('sanctum')->forgetUser();

    $this->withToken($limited->plainTextToken)->postJson('/api/v1/auth/logout')
        ->assertOk()
        ->assertExactJson(['message' => 'API token revoked successfully.']);

    expect(PersonalAccessToken::findToken($limited->plainTextToken))->toBeNull();
    expect($user->tokens()->sole()->id)->toBe($other->accessToken->id);

    Auth::guard('sanctum')->forgetUser();
    $this->withToken($limited->plainTextToken)->getJson('/api/v1/auth/me')
        ->assertUnauthorized();

    Auth::guard('sanctum')->forgetUser();
    $this->withToken($other->plainTextToken)->getJson('/api/v1/students')
        ->assertOk();
});
