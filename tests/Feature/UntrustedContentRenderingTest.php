<?php

use App\Models\Student;
use App\Models\User;
use App\Support\FormInput;

beforeEach(function (): void {
    request()->setLaravelSession(app('session.store'));
});

it('safely renders previously submitted student text', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $value = '<strong>Synthetic Student</strong>';

    $this->actingAs($staff)
        ->withSession([
            '_old_input' => [
                'first_name' => $value,
            ],
        ])
        ->get(route('students.create'))
        ->assertOk()
        ->assertSee(e($value), false)
        ->assertDontSee($value, false);
});

it('renders the student creation form when restored scalar input has an invalid type', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff)
        ->withSession([
            '_old_input' => [
                'first_name' => ['Synthetic'],
            ],
        ])
        ->get(route('students.create'))
        ->assertOk();

    $this->assertDatabaseCount('students', 0);
});

it('renders the student editing form when restored scalar input has an invalid type', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();

    $originalAttributes = $student->fresh()->getRawOriginal();

    ksort($originalAttributes);

    $this->actingAs($staff)
        ->withSession([
            '_old_input' => [
                'first_name' => ['Synthetic'],
            ],
        ])
        ->get(route('students.edit', $student))
        ->assertOk();

    $currentAttributes = $student->fresh()->getRawOriginal();

    ksort($currentAttributes);

    expect($currentAttributes)
        ->toBe($originalAttributes);
});

it('restores scalar form values safely', function (
    mixed $value,
    mixed $default,
    mixed $expected
): void {
    $this->withSession([
        '_old_input' => [
            'field' => $value,
        ],
    ]);

    expect(FormInput::scalar('field', $default))
        ->toBe($expected);
})->with([
    'ordinary text' => [
        'Synthetic', 'Default', 'Synthetic',
    ],
    'numeric string' => [
        '000123', null, '000123',
    ],
    'zero integer' => [
        0, 1, 0,
    ],
    'null value' => [
        null, 'Default', null,
    ],
    'invalid array' => [
        ['Synthetic'], 'Default', 'Default',
    ],
    'invalid nested array' => [
        [['Synthetic']], null, null,
    ],
]);

it('restores selection arrays without retaining invalid nested entries', function (
    mixed $value,
    array $expected
): void {
    $this->withSession([
        '_old_input' => [
            'subject_ids' => $value,
        ],
    ]);

    expect(FormInput::selection('subject_ids'))
        ->toBe($expected);
})->with([
    'valid identifiers' => [
        ['1', '2'], ['1', '2'],
    ],
    'empty selection' => [
        [], [],
    ],
    'invalid scalar' => [
        '1', [],
    ],
    'null selection' => [
        null, [],
    ],
    'mixed nested selection' => [
        ['1', ['2'], '3'], ['1', '3'],
    ],
]);

it('restores nested scalar form fields independently', function (): void {
    $this->withSession([
        '_old_input' => [
            'attendances' => [
                [
                    'status' => 'present',
                    'remarks' => ['Invalid'],
                ],
            ],
        ],
    ]);

    expect(FormInput::scalar('attendances.0.status'))
        ->toBe('present');

    expect(FormInput::scalar(
        'attendances.0.remarks',
        ''
    ))->toBe('');
});

it('uses safe defaults when previously submitted input is missing', function (): void {
    expect(FormInput::scalar('missing', 'Default'))
        ->toBe('Default');

    expect(FormInput::selection('missing', ['1']))
        ->toBe(['1']);
});

it('renders student forms after rejecting incorrectly typed submitted input', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $this->actingAs($staff)
        ->from(route('students.create'))
        ->post(route('students.store'), [
            'student_number' => 'SEC-RENDER-001',
            'first_name' => ['Synthetic'],
            'last_name' => 'Student',
            'enrollment_date' => '2026-01-15',
        ])
        ->assertRedirect(route('students.create'))
        ->assertSessionHasErrors('first_name');

    $this->get(route('students.create'))
        ->assertOk();

    $this->assertDatabaseCount('students', 0);
});
