<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Examination;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeExaminationRelationshipIntegrityContext(): array
{
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $year = AcademicYear::factory()->create([
        'year' => 2027,
        'name' => 'Academic Year 2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'name' => 'Term 1',
        'term_number' => 1,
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

    // Ensure the class-subject relationship exists.
    $academicClass->subjects()->syncWithoutDetaching([
        $assignment->subject_id,
    ]);

    $examination = Examination::factory()->create([
        'teaching_assignment_id' => $assignment->id,
        'academic_term_id' => $term->id,
        'created_by' => $admin->id,
        'exam_date' => '2027-02-10',
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
    ]);

    return compact(
        'admin',
        'year',
        'term',
        'academicClass',
        'assignment',
        'examination'
    );
}

function examinationTermUpdatePayload(
    AcademicTerm $term,
    array $overrides = []
): array {
    return array_replace([
        'name' => $term->name,
        'term_number' => $term->term_number,
        'start_date' => $term->start_date->toDateString(),
        'end_date' => $term->end_date->toDateString(),
    ], $overrides);
}

it('prevents removing a class subject with an upcoming examination', function (): void {
    $this->travelTo('2027-02-01');

    $context = makeExaminationRelationshipIntegrityContext();

    $class = $context['academicClass'];
    $subject = $context['assignment']->subject;

    $this->actingAs($context['admin'])
        ->delete(route('academic-classes.subjects.destroy', [
            'academicClass' => $class,
            'subject' => $subject,
        ]))
        ->assertSessionHasErrors('subject_id');

    expect(
        $class->fresh()
            ->subjects()
            ->whereKey($subject->id)
            ->exists()
    )->toBeTrue();
});

it('rejects academic term dates that exclude an examination', function (): void {
    $context = makeExaminationRelationshipIntegrityContext();

    $term = $context['term'];

    $this->actingAs($context['admin'])
        ->put(
            route('academic-terms.update', $term),
            examinationTermUpdatePayload($term, [
                'start_date' => '2027-02-11',
            ])
        )
        ->assertSessionHasErrors('start_date');

    expect($term->fresh()->start_date->toDateString())
        ->toBe('2027-01-01');

    $this->assertDatabaseHas('examinations', [
        'id' => $context['examination']->id,
        'academic_term_id' => $term->id,
    ]);
});

it('allows term date changes that preserve existing examinations', function (): void {
    $context = makeExaminationRelationshipIntegrityContext();

    $term = $context['term'];

    $this->actingAs($context['admin'])
        ->put(
            route('academic-terms.update', $term),
            examinationTermUpdatePayload($term, [
                'end_date' => '2027-04-15',
            ])
        )
        ->assertSessionHasNoErrors();

    expect($term->fresh()->end_date->toDateString())
        ->toBe('2027-04-15');
});
