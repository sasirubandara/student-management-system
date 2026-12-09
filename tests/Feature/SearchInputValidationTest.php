<?php

use App\Models\AuditLog;
use App\Models\User;

dataset('protected search routes', [
    'user directory' => [
        'users.index',
        User::ROLE_ADMIN,
    ],
    'student CSV export' => [
        'students.export',
        User::ROLE_STAFF,
    ],
    'academic class directory' => [
        'academic-classes.index',
        User::ROLE_STAFF,
    ],
    'academic year directory' => [
        'academic-years.index',
        User::ROLE_STAFF,
    ],
    'academic report student directory' => [
        'reports.students.index',
        User::ROLE_STAFF,
    ],
    'subject directory' => [
        'subjects.index',
        User::ROLE_STAFF,
    ],
    'teaching assignment directory' => [
        'teaching-assignments.index',
        User::ROLE_STAFF,
    ],
]);

dataset('valid search parameters', [
    'missing search parameter' => [
        [],
    ],
    'empty search parameter' => [
        ['search' => ''],
    ],
    'whitespace-only search parameter' => [
        ['search' => '   '],
    ],
    'ordinary search text' => [
        ['search' => 'Academic Record'],
    ],
    'Sinhala search text' => [
        ['search' => 'ශිෂ්‍ය වාර්තාව'],
    ],
    'Tamil search text' => [
        ['search' => 'மாணவர் பதிவு'],
    ],
    'maximum permitted search length' => [
        ['search' => str_repeat('a', 255)],
    ],
    'maximum permitted multibyte search length' => [
        ['search' => str_repeat('අ', 255)],
    ],
]);

dataset('invalid search parameters', [
    'search exceeding maximum length' => [
        ['search' => str_repeat('a', 256)],
    ],
    'multibyte search exceeding maximum length' => [
        ['search' => str_repeat('අ', 256)],
    ],
    'array search parameter' => [
        ['search' => ['Academic Record']],
    ],
    'nested array search parameter' => [
        ['search' => ['term' => ['Academic Record']]],
    ],
]);

it('accepts valid search parameters on protected search routes', function (
    string $routeName,
    string $role,
    array $parameters
): void {
    $user = User::factory()->create([
        'role' => $role,
        'is_active' => true,
    ]);

    $response = $this->actingAs($user)
        ->get(route($routeName, $parameters));

    $response->assertOk()
        ->assertSessionHasNoErrors();

    if ($routeName === 'students.export') {
        $response->assertDownload();

        $response->assertHeader(
            'Content-Type',
            'text/csv; charset=UTF-8'
        );
    }
})->with('protected search routes')
    ->with('valid search parameters');

it('rejects invalid search parameters on protected search routes', function (
    string $routeName,
    string $role,
    array $parameters
): void {
    $user = User::factory()->create([
        'role' => $role,
        'is_active' => true,
    ]);

    $originalExportAuditCount = AuditLog::query()
        ->where('event', 'student.csv_export_requested')
        ->count();

    $response = $this->actingAs($user)
        ->getJson(route($routeName, $parameters));

    $response->assertUnprocessable()
        ->assertJsonValidationErrors('search');

    expect(
        $response->headers->has('Content-Disposition')
    )->toBeFalse();

    expect(
        AuditLog::query()
            ->where('event', 'student.csv_export_requested')
            ->count()
    )->toBe($originalExportAuditCount);
})->with('protected search routes')
    ->with('invalid search parameters');

it('redirects browser requests with invalid search parameters', function (
    string $routeName,
    string $role,
    array $parameters
): void {
    $user = User::factory()->create([
        'role' => $role,
        'is_active' => true,
    ]);

    $returnUrl = route(
        $routeName === 'students.export'
            ? 'students.index'
            : $routeName
    );

    $originalExportAuditCount = AuditLog::query()
        ->where('event', 'student.csv_export_requested')
        ->count();

    $response = $this->actingAs($user)
        ->from($returnUrl)
        ->get(route($routeName, $parameters));

    $response->assertRedirect($returnUrl)
        ->assertSessionHasErrors('search');

    expect(
        $response->headers->has('Content-Disposition')
    )->toBeFalse();

    expect(
        AuditLog::query()
            ->where('event', 'student.csv_export_requested')
            ->count()
    )->toBe($originalExportAuditCount);
})->with('protected search routes')
    ->with('invalid search parameters');

it('requires authentication before processing invalid search parameters', function (
    string $routeName,
    string $role
): void {
    $this->actingAsGuest();

    $originalExportAuditCount = AuditLog::query()
        ->where('event', 'student.csv_export_requested')
        ->count();

    $response = $this->get(route($routeName, [
        'search' => str_repeat('a', 256),
    ]));

    $response->assertRedirect(route('login'));

    expect(
        $response->headers->has('Content-Disposition')
    )->toBeFalse();

    expect(
        AuditLog::query()
            ->where('event', 'student.csv_export_requested')
            ->count()
    )->toBe($originalExportAuditCount);
})->with('protected search routes');

it('enforces user directory authorization before search validation', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff)
        ->getJson(route('users.index', [
            'search' => str_repeat('a', 256),
        ]))
        ->assertForbidden();
});
