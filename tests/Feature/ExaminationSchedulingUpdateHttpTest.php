<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Examination;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeExaminationUpdateSchedulingContext(): array
{
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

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

    return compact(
        'admin',
        'year',
        'term',
        'academicClass',
        'assignment'
    );
}

function makeExaminationUpdateRecord(
    array $context,
    array $overrides = []
): Examination {
    return Examination::factory()->create(array_replace([
        'teaching_assignment_id' => $context['assignment']->id,
        'academic_term_id' => $context['term']->id,
        'created_by' => $context['admin']->id,
        'exam_date' => '2027-02-10',
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
        'maximum_marks' => '100.00',
        'pass_marks' => '40.00',
    ], $overrides));
}

function examinationUpdatePayload(
    Examination $examination,
    array $overrides = []
): array {
    return array_replace([
        'teaching_assignment_id' => $examination->teaching_assignment_id,
        'academic_term_id' => $examination->academic_term_id,
        'title' => $examination->title,
        'exam_type' => $examination->exam_type,
        'exam_date' => $examination->exam_date->toDateString(),
        'start_time' => substr($examination->start_time, 0, 5),
        'end_time' => substr($examination->end_time, 0, 5),
        'maximum_marks' => $examination->maximum_marks,
        'pass_marks' => $examination->pass_marks,
        'description' => $examination->description,
    ], $overrides);
}

it('allows rescheduling to a free time slot', function (): void {
    $context = makeExaminationUpdateSchedulingContext();

    $examination = makeExaminationUpdateRecord($context);

    $this->actingAs($context['admin'])
        ->put(
            route('examinations.update', $examination),
            examinationUpdatePayload($examination, [
                'start_time' => '11:00',
                'end_time' => '13:00',
            ])
        )
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $saved = $examination->fresh();

    expect(substr($saved->start_time, 0, 5))->toBe('11:00')
        ->and(substr($saved->end_time, 0, 5))->toBe('13:00');
});

it('rejects rescheduling into another examination', function (): void {
    $context = makeExaminationUpdateSchedulingContext();

    $first = makeExaminationUpdateRecord($context, [
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
    ]);

    $second = makeExaminationUpdateRecord($context, [
        'start_time' => '12:00:00',
        'end_time' => '14:00:00',
    ]);

    $this->actingAs($context['admin'])
        ->from(route('examinations.edit', $second))
        ->put(
            route('examinations.update', $second),
            examinationUpdatePayload($second, [
                'start_time' => '10:00',
                'end_time' => '12:00',
            ])
        )
        ->assertSessionHasErrors('start_time');

    expect(substr($second->fresh()->start_time, 0, 5))
        ->toBe('12:00');
});

it('rejects moving an examination outside its term dates', function (): void {
    $context = makeExaminationUpdateSchedulingContext();

    $examination = makeExaminationUpdateRecord($context);

    $this->actingAs($context['admin'])
        ->put(
            route('examinations.update', $examination),
            examinationUpdatePayload($examination, [
                'exam_date' => '2027-04-01',
            ])
        )
        ->assertSessionHasErrors('exam_date');

    expect($examination->fresh()->exam_date->toDateString())
        ->toBe('2027-02-10');
});

it('preserves scheduling when an older edit form omits its fields', function (): void {
    $context = makeExaminationUpdateSchedulingContext();

    $examination = makeExaminationUpdateRecord($context);

    $payload = examinationUpdatePayload($examination, [
        'title' => 'Updated Examination',
    ]);

    unset(
        $payload['academic_term_id'],
        $payload['start_time'],
        $payload['end_time']
    );

    $this->actingAs($context['admin'])
        ->put(route('examinations.update', $examination), $payload)
        ->assertSessionHasNoErrors();

    $saved = $examination->fresh();

    expect($saved->title)->toBe('Updated Examination')
        ->and($saved->academic_term_id)
        ->toBe($context['term']->id)
        ->and(substr($saved->start_time, 0, 5))->toBe('09:00')
        ->and(substr($saved->end_time, 0, 5))->toBe('11:00');
});

it('allows clearing all examination scheduling fields together', function (): void {
    $context = makeExaminationUpdateSchedulingContext();

    $examination = makeExaminationUpdateRecord($context);

    $payload = examinationUpdatePayload($examination, [
        'academic_term_id' => null,
        'start_time' => null,
        'end_time' => null,
    ]);

    $this->actingAs($context['admin'])
        ->put(route('examinations.update', $examination), $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $saved = $examination->fresh();

    expect($saved->academic_term_id)->toBeNull()
        ->and($saved->start_time)->toBeNull()
        ->and($saved->end_time)->toBeNull();
});
