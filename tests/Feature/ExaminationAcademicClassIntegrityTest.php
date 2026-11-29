<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Examination;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeExaminationClassIntegrityContext(): array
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

    $examination = Examination::factory()->create([
        'teaching_assignment_id' => $assignment->id,
        'academic_term_id' => $term->id,
        'created_by' => $admin->id,
        'exam_date' => '2027-02-10',
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
    ]);

    return compact('admin', 'academicClass', 'examination');
}

function academicClassIntegrityPayload(
    AcademicClass $academicClass,
    array $overrides = []
): array {
    return array_replace([
        'name' => $academicClass->name,
        'code' => $academicClass->code,
        'grade_level' => $academicClass->grade_level,
        'academic_year' => $academicClass->academic_year,
        'description' => $academicClass->description,
        'status' => $academicClass->status,
    ], $overrides);
}

it('prevents deactivating a class with an upcoming examination', function (): void {
    $this->travelTo('2027-02-01');

    $context = makeExaminationClassIntegrityContext();

    $academicClass = $context['academicClass'];

    $this->actingAs($context['admin'])
        ->put(
            route('academic-classes.update', $academicClass),
            academicClassIntegrityPayload($academicClass, [
                'status' => AcademicClass::STATUS_INACTIVE,
            ])
        )
        ->assertSessionHasErrors('status');

    expect($academicClass->fresh()->status)
        ->toBe(AcademicClass::STATUS_ACTIVE);
});

it('prevents archiving a class with an upcoming examination', function (): void {
    $this->travelTo('2027-02-01');

    $context = makeExaminationClassIntegrityContext();

    $academicClass = $context['academicClass'];

    $this->actingAs($context['admin'])
        ->delete(route('academic-classes.destroy', $academicClass))
        ->assertSessionHasErrors('academic_class_id');

    expect($academicClass->fresh()->trashed())->toBeFalse();
});

it('protects the academic year of a class with historical examinations', function (): void {
    $this->travelTo('2027-04-01');

    $context = makeExaminationClassIntegrityContext();

    AcademicYear::factory()->create([
        'year' => 2028,
        'name' => 'Academic Year 2028',
        'start_date' => '2028-01-01',
        'end_date' => '2028-12-31',
    ]);

    $academicClass = $context['academicClass'];

    $this->actingAs($context['admin'])
        ->put(
            route('academic-classes.update', $academicClass),
            academicClassIntegrityPayload($academicClass, [
                'academic_year' => 2028,
            ])
        )
        ->assertSessionHasErrors('academic_year');

    expect($academicClass->fresh()->academic_year)->toBe(2027);

    $this->assertDatabaseHas('examinations', [
        'id' => $context['examination']->id,
    ]);
});
