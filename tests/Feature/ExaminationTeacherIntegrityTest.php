<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Examination;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeExaminationTeacherIntegrityContext(): array
{
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $teacher = Teacher::factory()->create([
        'status' => Teacher::STATUS_ACTIVE,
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
    ]);

    $assignment = TeachingAssignment::factory()->create([
        'teacher_id' => $teacher->id,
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

    return compact(
        'admin',
        'teacher',
        'year',
        'term',
        'academicClass',
        'assignment',
        'examination'
    );
}

it('prevents archiving a teacher with an upcoming scheduled examination', function (): void {
    $context = makeExaminationTeacherIntegrityContext();

    $this->actingAs($context['admin'])
        ->from(route('teachers.show', $context['teacher']))
        ->delete(route('teachers.destroy', $context['teacher']))
        ->assertSessionHasErrors('teacher_id');

    expect($context['teacher']->fresh()->trashed())
        ->toBeFalse();

    $this->assertDatabaseHas('examinations', [
        'id' => $context['examination']->id,
    ]);
});

it('preserves an examination after a rejected teacher archive', function (): void {
    $context = makeExaminationTeacherIntegrityContext();

    $this->actingAs($context['admin'])
        ->delete(route('teachers.destroy', $context['teacher']))
        ->assertSessionHasErrors('teacher_id');

    $examination = $context['examination']->fresh();

    expect($examination)->not->toBeNull()
        ->and($examination->teaching_assignment_id)
        ->toBe($context['assignment']->id)
        ->and(substr($examination->start_time, 0, 5))
        ->toBe('09:00');
});
