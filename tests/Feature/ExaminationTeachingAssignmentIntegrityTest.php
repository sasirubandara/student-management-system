<?php

use App\Models\Examination;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeExaminationAssignmentIntegrityContext(): array
{
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $assignment = TeachingAssignment::factory()->create();

    $examination = Examination::factory()->create([
        'teaching_assignment_id' => $assignment->id,
        'created_by' => $admin->id,

        // An unscheduled examination must also be protected.
        'academic_term_id' => null,
        'start_time' => null,
        'end_time' => null,
    ]);

    return compact('admin', 'assignment', 'examination');
}

it('prevents changing the teacher of an assignment referenced by an examination', function (): void {
    $context = makeExaminationAssignmentIntegrityContext();

    $replacementTeacher = Teacher::factory()->create([
        'status' => Teacher::STATUS_ACTIVE,
    ]);

    $assignment = $context['assignment'];

    $this->actingAs($context['admin'])
        ->put(
            route('teaching-assignments.update', $assignment),
            [
                'teacher_id' => $replacementTeacher->id,
                'academic_class_id' => $assignment->academic_class_id,
                'subject_id' => $assignment->subject_id,
            ]
        )
        ->assertSessionHasErrors('teacher_id');

    expect($assignment->fresh()->teacher_id)
        ->toBe($assignment->teacher_id);

    expect($context['examination']->fresh()->teaching_assignment_id)
        ->toBe($assignment->id);
});

it('prevents deleting an assignment referenced by an examination', function (): void {
    $context = makeExaminationAssignmentIntegrityContext();

    $assignment = $context['assignment'];

    $this->actingAs($context['admin'])
        ->delete(
            route('teaching-assignments.destroy', $assignment)
        )
        ->assertSessionHasErrors('teaching_assignment_id');

    $this->assertDatabaseHas('teaching_assignments', [
        'id' => $assignment->id,
    ]);

    $this->assertDatabaseHas('examinations', [
        'id' => $context['examination']->id,
        'teaching_assignment_id' => $assignment->id,
    ]);
});

it('allows changing an unused assignment when its new relationships are valid', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $assignment = TeachingAssignment::factory()->create();

    $replacementTeacher = Teacher::factory()->create([
        'status' => Teacher::STATUS_ACTIVE,
    ]);

    $this->actingAs($admin)
        ->put(
            route('teaching-assignments.update', $assignment),
            [
                'teacher_id' => $replacementTeacher->id,
                'academic_class_id' => $assignment->academic_class_id,
                'subject_id' => $assignment->subject_id,
            ]
        )
        ->assertSessionHasNoErrors();

    expect($assignment->fresh()->teacher_id)
        ->toBe($replacementTeacher->id);
});
