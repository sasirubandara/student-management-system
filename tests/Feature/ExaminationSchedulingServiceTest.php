<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Examination;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Examinations\ExaminationSchedulingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function makeExaminationSchedulingContext(): array
{
    $year = AcademicYear::factory()->create([
        'year' => 2027,
        'name' => 'Academic Year 2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'start_date' => '2027-01-01',
        'end_date' => '2027-03-31',
    ]);

    $academicClass = AcademicClass::factory()->create([
        'academic_year' => 2027,
        'status' => AcademicClass::STATUS_ACTIVE,
    ]);

    $assignment = TeachingAssignment::factory()->create([
        'academic_class_id' => $academicClass->id,
    ]);

    $actor = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    return compact(
        'year',
        'term',
        'academicClass',
        'assignment',
        'actor'
    );
}

function examinationScheduleAttributes(
    array $context,
    array $overrides = []
): array {
    return array_replace([
        'academic_term_id' => $context['term']->id,
        'teaching_assignment_id' => $context['assignment']->id,
        'exam_date' => '2027-02-10',
        'start_time' => '09:00',
        'end_time' => '11:00',
    ], $overrides);
}

function createScheduledExamination(
    array $context,
    array $overrides = []
): Examination {
    $attributes = examinationScheduleAttributes(
        $context,
        $overrides
    );

    return app(ExaminationSchedulingService::class)->run(
        $attributes,
        fn () => Examination::factory()->create([
            ...$attributes,
            'created_by' => $context['actor']->id,
        ])
    );
}

it('creates a valid scheduled examination', function (): void {
    $context = makeExaminationSchedulingContext();

    $examination = createScheduledExamination($context);

    expect($examination->exists)->toBeTrue()
        ->and($examination->academic_term_id)
        ->toBe($context['term']->id);

    $this->assertDatabaseHas('examinations', [
        'id' => $examination->id,
        'academic_term_id' => $context['term']->id,
        'start_time' => '09:00',
        'end_time' => '11:00',
    ]);
});

it('preserves legacy examinations without scheduling fields', function (): void {
    $context = makeExaminationSchedulingContext();

    $attributes = [
        'teaching_assignment_id' => $context['assignment']->id,
        'exam_date' => '2027-02-10',
    ];

    $examination = app(ExaminationSchedulingService::class)->run(
        $attributes,
        fn () => Examination::factory()->create([
            ...$attributes,
            'created_by' => $context['actor']->id,
        ])
    );

    expect($examination->academic_term_id)->toBeNull()
        ->and($examination->start_time)->toBeNull()
        ->and($examination->end_time)->toBeNull();
});

it('rejects incomplete scheduling details', function (): void {
    $context = makeExaminationSchedulingContext();

    expect(fn () => createScheduledExamination($context, [
        'end_time' => null,
    ]))->toThrow(ValidationException::class);

    expect(Examination::query()->count())->toBe(0);
});

it('rejects examinations outside their academic term', function (): void {
    $context = makeExaminationSchedulingContext();

    expect(fn () => createScheduledExamination($context, [
        'exam_date' => '2027-04-01',
    ]))->toThrow(ValidationException::class);

    expect(Examination::query()->count())->toBe(0);
});

it('rejects examinations for a mismatched academic year', function (): void {
    $context = makeExaminationSchedulingContext();

    $otherClass = AcademicClass::factory()->create([
        'academic_year' => 2028,
    ]);

    $otherAssignment = TeachingAssignment::factory()->create([
        'academic_class_id' => $otherClass->id,
    ]);

    expect(fn () => createScheduledExamination($context, [
        'teaching_assignment_id' => $otherAssignment->id,
    ]))->toThrow(ValidationException::class);
});

it('rejects overlapping examinations for the same class', function (): void {
    $context = makeExaminationSchedulingContext();

    createScheduledExamination($context);

    $otherAssignment = TeachingAssignment::factory()->create([
        'academic_class_id' => $context['academicClass']->id,
    ]);

    expect(fn () => createScheduledExamination($context, [
        'teaching_assignment_id' => $otherAssignment->id,
        'start_time' => '10:00',
        'end_time' => '12:00',
    ]))->toThrow(ValidationException::class);

    expect(Examination::query()->count())->toBe(1);
});

it('rejects overlapping examinations for the same teacher', function (): void {
    $context = makeExaminationSchedulingContext();

    createScheduledExamination($context);

    $otherClass = AcademicClass::factory()->create([
        'academic_year' => 2027,
    ]);

    $otherAssignment = TeachingAssignment::factory()->create([
        'teacher_id' => $context['assignment']->teacher_id,
        'academic_class_id' => $otherClass->id,
    ]);

    expect(fn () => createScheduledExamination($context, [
        'teaching_assignment_id' => $otherAssignment->id,
        'start_time' => '10:30',
        'end_time' => '11:30',
    ]))->toThrow(ValidationException::class);

    expect(Examination::query()->count())->toBe(1);
});

it('allows adjacent examinations without an overlap', function (): void {
    $context = makeExaminationSchedulingContext();

    createScheduledExamination($context);

    $second = createScheduledExamination($context, [
        'start_time' => '11:00',
        'end_time' => '12:00',
    ]);

    expect($second->exists)->toBeTrue()
        ->and(Examination::query()->count())->toBe(2);
});

it('does not consider an examination a conflict with itself', function (): void {
    $context = makeExaminationSchedulingContext();

    $examination = createScheduledExamination($context);

    $attributes = examinationScheduleAttributes($context);

    app(ExaminationSchedulingService::class)->run(
        $attributes,
        function () use ($examination): void {
            $examination->update([
                'description' => 'Updated examination details',
            ]);
        },
        $examination
    );

    expect($examination->fresh()->description)
        ->toBe('Updated examination details');
});

it('rejects scheduling examinations for inactive teachers', function (): void {
    $context = makeExaminationSchedulingContext();

    Teacher::query()
        ->whereKey($context['assignment']->teacher_id)
        ->update(['status' => Teacher::STATUS_INACTIVE]);

    expect(fn () => createScheduledExamination($context))
        ->toThrow(ValidationException::class);

    expect(Examination::query()->count())->toBe(0);
});

it('rejects an examination whose end time is before its start', function (): void {
    $context = makeExaminationSchedulingContext();

    expect(fn () => createScheduledExamination($context, [
        'start_time' => '11:00',
        'end_time' => '09:00',
    ]))->toThrow(ValidationException::class);
});

it('resolves scheduling attributes within the protected transaction', function (): void {
    $context = makeExaminationSchedulingContext();

    $service = app(ExaminationSchedulingService::class);

    $resolvedInsideTransaction = false;
    $callbackExecuted = false;

    $service->run(
        function () use (
            $context,
            &$resolvedInsideTransaction
        ): array {
            $resolvedInsideTransaction =
                DB::transactionLevel() > 0;

            return examinationScheduleAttributes($context);
        },
        function () use (&$callbackExecuted): void {
            $callbackExecuted = true;
        }
    );

    expect($resolvedInsideTransaction)->toBeTrue()
        ->and($callbackExecuted)->toBeTrue();
});
