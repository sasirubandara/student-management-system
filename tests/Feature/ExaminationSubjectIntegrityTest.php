<?php

use App\Models\AcademicTerm;
use App\Models\Examination;
use App\Models\Subject;
use App\Models\TeachingAssignment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeExaminationSubjectIntegrityContext(): array
{
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $subject = Subject::factory()->create([
        'status' => Subject::STATUS_ACTIVE,
    ]);

    $assignment = TeachingAssignment::factory()->create([
        'subject_id' => $subject->id,
    ]);

    return compact('admin', 'subject', 'assignment');
}

function makeSubjectIntegrityExamination(
    array $context,
    string $examDate
): Examination {
    return Examination::factory()->create([
        'teaching_assignment_id' => $context['assignment']->id,
        'created_by' => $context['admin']->id,
        'exam_date' => $examDate,
        'academic_term_id' => AcademicTerm::factory()->create()->id,
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
    ]);
}

it('rejects archiving a subject with an upcoming scheduled examination', function (): void {
    $this->travelTo(Carbon::parse('2027-02-01'));

    $context = makeExaminationSubjectIntegrityContext();

    $examination = makeSubjectIntegrityExamination(
        $context,
        '2027-02-10'
    );

    $this->actingAs($context['admin'])
        ->from(route('subjects.show', $context['subject']))
        ->delete(route('subjects.destroy', $context['subject']))
        ->assertSessionHasErrors('subject_id');

    expect($context['subject']->fresh()->trashed())->toBeFalse();

    $this->assertDatabaseHas('examinations', [
        'id' => $examination->id,
    ]);
});

it('allows archiving when only historical examinations exist', function (): void {
    $this->travelTo(Carbon::parse('2027-02-01'));

    $context = makeExaminationSubjectIntegrityContext();

    $examination = makeSubjectIntegrityExamination(
        $context,
        '2027-01-10'
    );

    $this->actingAs($context['admin'])
        ->delete(route('subjects.destroy', $context['subject']))
        ->assertRedirect(route('subjects.index'));

    expect($context['subject']->fresh()->trashed())->toBeTrue();

    $this->assertDatabaseHas('examinations', [
        'id' => $examination->id,
    ]);
});

it('preserves the examination after a rejected archive', function (): void {
    $this->travelTo(Carbon::parse('2027-02-01'));

    $context = makeExaminationSubjectIntegrityContext();

    $examination = makeSubjectIntegrityExamination(
        $context,
        '2027-02-10'
    );

    $this->actingAs($context['admin'])
        ->delete(route('subjects.destroy', $context['subject']))
        ->assertSessionHasErrors('subject_id');

    expect($examination->fresh()->teaching_assignment_id)
        ->toBe($context['assignment']->id);
});
