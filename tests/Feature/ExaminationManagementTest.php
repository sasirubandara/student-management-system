<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Examination;
use App\Models\ExaminationResult;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Examination Test Helpers
|--------------------------------------------------------------------------
*/

function makeExaminationManagementContext(): array
{
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $teacher = Teacher::factory()->create([
        'status' => Teacher::STATUS_ACTIVE,
    ]);

    $academicClass = AcademicClass::factory()->create([
        'status' => AcademicClass::STATUS_ACTIVE,
    ]);

    $subject = Subject::factory()->create([
        'status' => Subject::STATUS_ACTIVE,
    ]);

    $teachingAssignment = TeachingAssignment::factory()->create([
        'teacher_id' => $teacher->id,
        'academic_class_id' => $academicClass->id,
        'subject_id' => $subject->id,
    ]);

    $student = Student::factory()->create([
        'status' => Student::STATUS_ACTIVE,
    ]);

    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => $student->id,
        'academic_class_id' => $academicClass->id,
        'status' => StudentEnrollment::STATUS_ACTIVE,
    ]);

    return compact(
        'admin',
        'staff',
        'teacher',
        'academicClass',
        'subject',
        'teachingAssignment',
        'student',
        'enrollment'
    );
}

function makeExaminationManagementExamination(
    array $context,
    array $attributes = []
): Examination {
    return Examination::factory()->create(array_merge([
        'teaching_assignment_id' => $context['teachingAssignment']->id,
        'created_by' => $context['admin']->id,
        'maximum_marks' => '100.00',
        'pass_marks' => '40.00',
    ], $attributes));
}

function makeExaminationManagementEnrollment(
    AcademicClass $academicClass,
    array $studentAttributes = [],
    array $enrollmentAttributes = []
): array {
    $student = Student::factory()->create(array_merge([
        'status' => Student::STATUS_ACTIVE,
    ], $studentAttributes));

    $enrollment = StudentEnrollment::factory()->create(array_merge([
        'student_id' => $student->id,
        'academic_class_id' => $academicClass->id,
        'status' => StudentEnrollment::STATUS_ACTIVE,
    ], $enrollmentAttributes));

    return compact('student', 'enrollment');
}

function makeExaminationManagementResult(
    Examination $examination,
    StudentEnrollment $enrollment,
    array $attributes = []
): ExaminationResult {
    return ExaminationResult::factory()
        ->forExamination($examination)
        ->forEnrollment($enrollment)
        ->create(array_merge([
            'marks_obtained' => '75.00',
            'remarks' => null,
        ], $attributes));
}

/*
|--------------------------------------------------------------------------
| Examination Listing and Viewing
|--------------------------------------------------------------------------
*/

it('allows administrators to view examinations', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['admin'])
        ->get(route('examinations.index'));

    $response->assertOk()
        ->assertSee($examination->title)
        ->assertSee($context['teacher']->teacher_number)
        ->assertSee($context['academicClass']->name)
        ->assertSee($context['subject']->name);
});

it('allows staff users to view examinations', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['staff'])
        ->get(route('examinations.index'));

    $response->assertOk()
        ->assertSee($examination->title);
});

it('displays the examination navigation link to authorized users', function (): void {
    $context = makeExaminationManagementContext();

    $response = $this->actingAs($context['staff'])
        ->get(route('examinations.index'));

    $response->assertOk()
        ->assertSee(route('examinations.index'), false);
});

it('allows administrators and staff to view examination details', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['staff'])
        ->get(route('examinations.show', $examination));

    $response->assertOk()
        ->assertSee($examination->title)
        ->assertSee($context['teacher']->teacher_number)
        ->assertSee($context['academicClass']->name)
        ->assertSee($context['subject']->name);
});

it('searches examinations by title', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context, [
        'title' => 'UNIQUE EXAMINATION SEARCH',
    ]);

    $response = $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'search' => 'UNIQUE EXAMINATION SEARCH',
        ]));

    $response->assertOk()
        ->assertSee($examination->title);
});

it('searches examinations by teacher number', function (): void {
    $context = makeExaminationManagementContext();

    $context['teacher']->update([
        'teacher_number' => 'TCH-EXAM-SEARCH-001',
    ]);

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'search' => 'TCH-EXAM-SEARCH-001',
        ]));

    $response->assertOk()
        ->assertSee($examination->title);
});

it('searches examinations by academic class code', function (): void {
    $context = makeExaminationManagementContext();

    $context['academicClass']
        ->forceFill([
            'code' => 'EXAM-CLASS-SEARCH',
        ])
        ->save();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'search' => 'EXAM-CLASS-SEARCH',
        ]));

    $response->assertOk()
        ->assertSee($examination->title);
});

it('searches examinations by subject code', function (): void {
    $context = makeExaminationManagementContext();

    $context['subject']
        ->forceFill([
            'code' => 'EXAM-SUBJECT-SEARCH',
        ])
        ->save();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'search' => 'EXAM-SUBJECT-SEARCH',
        ]));

    $response->assertOk()
        ->assertSee($examination->title);
});

it('paginates examinations with ten records per page', function (): void {
    $context = makeExaminationManagementContext();

    Examination::factory()
        ->count(12)
        ->create([
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'created_by' => $context['admin']->id,
        ]);

    $response = $this->actingAs($context['admin'])
        ->get(route('examinations.index'));

    $response->assertOk()
        ->assertViewHas('examinations', function ($examinations) {
            return $examinations->perPage() === 10
                && $examinations->total() === 12;
        });
});

/*
|--------------------------------------------------------------------------
| Examination Creation
|--------------------------------------------------------------------------
*/

it('allows administrators to view the examination creation form', function (): void {
    $context = makeExaminationManagementContext();

    $response = $this->actingAs($context['admin'])
        ->get(route('examinations.create'));

    $response->assertOk()
        ->assertSee($context['teacher']->teacher_number)
        ->assertSee($context['subject']->name);
});

it('allows staff users to view the examination creation form', function (): void {
    $context = makeExaminationManagementContext();

    $response = $this->actingAs($context['staff'])
        ->get(route('examinations.create'));

    $response->assertOk();
});

it('allows administrators to create examinations', function (): void {
    $context = makeExaminationManagementContext();

    $response = $this->actingAs($context['admin'])
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'First Term Examination',
            'exam_type' => Examination::TYPE_TERM_EXAMINATION,
            'exam_date' => now()->toDateString(),
            'maximum_marks' => 100,
            'pass_marks' => 40,
        ]);

    $examination = Examination::query()
        ->where('title', 'First Term Examination')
        ->first();

    $response->assertRedirect(
        route('examinations.show', $examination)
    );

    expect($examination)->not->toBeNull()
        ->and($examination->created_by)->toBe($context['admin']->id);

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'examination.created',
        'auditable_type' => $examination->getMorphClass(),
        'auditable_id' => $examination->id,
        'user_id' => $context['admin']->id,
    ]);
});

it('allows staff users to create examinations', function (): void {
    $context = makeExaminationManagementContext();

    $response = $this->actingAs($context['staff'])
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Staff Created Examination',
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => now()->toDateString(),
            'maximum_marks' => 50,
            'pass_marks' => 20,
        ]);

    $response->assertRedirect();

    $this->assertDatabaseHas('examinations', [
        'title' => 'Staff Created Examination',
        'created_by' => $context['staff']->id,
    ]);

    $examination = Examination::query()
        ->where('title', 'Staff Created Examination')
        ->firstOrFail();

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'examination.created',
        'auditable_type' => $examination->getMorphClass(),
        'auditable_id' => $examination->id,
        'user_id' => $context['staff']->id,
    ]);
});

it('notifies other active users when an examination is created', function (): void {
    $context = makeExaminationManagementContext();

    $inactiveUser = User::factory()->create([
        'is_active' => false,
    ]);

    $examDate = now()->toDateString();

    $response = $this->actingAs($context['admin'])
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Notification Test Examination',
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => $examDate,
            'maximum_marks' => 100,
            'pass_marks' => 40,
        ]);

    $examination = Examination::query()
        ->where('title', 'Notification Test Examination')
        ->firstOrFail();

    $response->assertRedirect(
        route('examinations.show', $examination)
    );

    // Another active user receives the notification.
    $notification = $context['staff']->notifications()
        ->where('type', 'examination.created')
        ->firstOrFail();

    expect($notification->data)->toMatchArray([
        'event' => 'examination.created',
        'title' => 'New examination scheduled',
        'url' => route('examinations.show', $examination),
        'icon' => 'clipboard-check',
    ]);

    // Verify the examination details in the notification message.
    $message = $notification->data['message'];

    expect($message)
        ->toContain('Notification Test Examination')
        ->toContain($context['academicClass']->name)
        ->toContain($context['subject']->name)
        ->toContain($examination->exam_date->format('M d, Y'));

    // The administrator must not receive their own notification.
    expect(
        $context['admin']->notifications()
            ->where('type', 'examination.created')
            ->exists()
    )->toBeFalse();

    // Inactive users must not receive notifications.
    expect(
        $inactiveUser->notifications()
            ->where('type', 'examination.created')
            ->exists()
    )->toBeFalse();
});

it('rejects duplicate examinations for the same assignment title and date', function (): void {
    $context = makeExaminationManagementContext();

    makeExaminationManagementExamination($context, [
        'title' => 'Duplicate Examination',
        'exam_date' => '2026-11-10',
    ]);

    $response = $this->actingAs($context['admin'])
        ->from(route('examinations.create'))
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Duplicate Examination',
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => '2026-11-10',
            'maximum_marks' => 100,
            'pass_marks' => 40,
        ]);

    $response->assertSessionHasErrors('title');

    expect(
        Examination::where('title', 'Duplicate Examination')->count()
    )->toBe(1);
});

it('requires mandatory examination fields', function (): void {
    $context = makeExaminationManagementContext();

    $response = $this->actingAs($context['admin'])
        ->post(route('examinations.store'), []);

    $response->assertSessionHasErrors([
        'teaching_assignment_id',
        'title',
        'exam_type',
        'exam_date',
        'maximum_marks',
    ]);
});

it('rejects invalid examination types', function (): void {
    $context = makeExaminationManagementContext();

    $response = $this->actingAs($context['admin'])
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Invalid Type Examination',
            'exam_type' => 'invalid_type',
            'exam_date' => now()->toDateString(),
            'maximum_marks' => 100,
        ]);

    $response->assertSessionHasErrors('exam_type');

    $this->assertDatabaseCount('notifications', 0);
});

it('rejects zero maximum marks', function (): void {
    $context = makeExaminationManagementContext();

    $response = $this->actingAs($context['admin'])
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Invalid Marks Examination',
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => now()->toDateString(),
            'maximum_marks' => 0,
        ]);

    $response->assertSessionHasErrors('maximum_marks');
});

it('rejects pass marks greater than maximum marks', function (): void {
    $context = makeExaminationManagementContext();

    $response = $this->actingAs($context['admin'])
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Invalid Pass Marks',
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => now()->toDateString(),
            'maximum_marks' => 50,
            'pass_marks' => 60,
        ]);

    $response->assertSessionHasErrors('pass_marks');
});

it('rejects examinations for inactive teachers', function (): void {
    $context = makeExaminationManagementContext();

    $context['teacher']->update([
        'status' => Teacher::STATUS_INACTIVE,
    ]);

    $response = $this->actingAs($context['admin'])
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Inactive Teacher Examination',
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => now()->toDateString(),
            'maximum_marks' => 100,
        ]);

    $response->assertSessionHasErrors('teaching_assignment_id');
});

it('rejects examinations for inactive academic classes', function (): void {
    $context = makeExaminationManagementContext();

    $context['academicClass']->update([
        'status' => AcademicClass::STATUS_INACTIVE,
    ]);

    $response = $this->actingAs($context['admin'])
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Inactive Class Examination',
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => now()->toDateString(),
            'maximum_marks' => 100,
        ]);

    $response->assertSessionHasErrors('teaching_assignment_id');
});

it('rejects examinations for inactive subjects', function (): void {
    $context = makeExaminationManagementContext();

    $context['subject']->update([
        'status' => Subject::STATUS_INACTIVE,
    ]);

    $response = $this->actingAs($context['admin'])
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Inactive Subject Examination',
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => now()->toDateString(),
            'maximum_marks' => 100,
        ]);

    $response->assertSessionHasErrors('teaching_assignment_id');
});

/*
|--------------------------------------------------------------------------
| Examination Updates
|--------------------------------------------------------------------------
*/

it('allows administrators and staff to edit examinations', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['staff'])
        ->get(route('examinations.edit', $examination));

    $response->assertOk()
        ->assertSee($examination->title);
});

it('allows administrators to update examination information', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context, [
        'exam_type' => Examination::TYPE_QUIZ,
    ]);

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.update', $examination), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Updated Examination Title',
            'exam_type' => Examination::TYPE_MIDTERM,
            'exam_date' => now()->toDateString(),
            'maximum_marks' => 100,
            'pass_marks' => 40,
        ]);

    $response->assertRedirect(
        route('examinations.show', $examination)
    );

    $this->assertDatabaseHas('examinations', [
        'id' => $examination->id,
        'title' => 'Updated Examination Title',
    ]);

    $auditLog = AuditLog::query()
        ->where('event', 'examination.updated')
        ->where('auditable_id', $examination->id)
        ->firstOrFail();

    expect($auditLog->user_id)->toBe($context['admin']->id)
        ->and($auditLog->properties['changed_fields'])
        ->toContain('title')
        ->toContain('exam_type');
});

it('prevents duplicate examination details during updates', function (): void {
    $context = makeExaminationManagementContext();

    $first = makeExaminationManagementExamination($context, [
        'title' => 'Existing Examination',
    ]);

    $second = makeExaminationManagementExamination($context, [
        'title' => 'Second Examination',
    ]);

    $response = $this->actingAs($context['admin'])
        ->from(route('examinations.edit', $second))
        ->put(route('examinations.update', $second), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => $first->title,
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => $first->exam_date->toDateString(),
            'maximum_marks' => 100,
            'pass_marks' => 40,
        ]);

    $response->assertSessionHasErrors('title');
});

it('prevents changing the teaching assignment after results exist', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    makeExaminationManagementResult(
        $examination,
        $context['enrollment']
    );

    $otherAssignment = TeachingAssignment::factory()->create();

    $response = $this->actingAs($context['admin'])
        ->from(route('examinations.edit', $examination))
        ->put(route('examinations.update', $examination), [
            'teaching_assignment_id' => $otherAssignment->id,
            'title' => $examination->title,
            'exam_type' => $examination->exam_type,
            'exam_date' => $examination->exam_date->toDateString(),
            'maximum_marks' => 100,
            'pass_marks' => 40,
        ]);

    $response->assertSessionHasErrors('teaching_assignment_id');
});

it('prevents reducing maximum marks below existing results', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    makeExaminationManagementResult(
        $examination,
        $context['enrollment'],
        ['marks_obtained' => '80.00']
    );

    $response = $this->actingAs($context['admin'])
        ->from(route('examinations.edit', $examination))
        ->put(route('examinations.update', $examination), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => $examination->title,
            'exam_type' => $examination->exam_type,
            'exam_date' => $examination->exam_date->toDateString(),
            'maximum_marks' => 70,
            'pass_marks' => 40,
        ]);

    $response->assertSessionHasErrors('maximum_marks');
});

it('recalculates existing grades when maximum marks change', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $result = makeExaminationManagementResult(
        $examination,
        $context['enrollment'],
        ['marks_obtained' => '80.00']
    );

    expect($result->fresh()->grade)->toBe('B');

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.update', $examination), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => $examination->title,
            'exam_type' => $examination->exam_type,
            'exam_date' => $examination->exam_date->toDateString(),
            'maximum_marks' => 90,
            'pass_marks' => 40,
        ]);

    $response->assertRedirect();

    expect($result->fresh()->grade)->toBe('A');

    $auditLog = AuditLog::query()
        ->where('event', 'examination.updated')
        ->where('auditable_id', $examination->id)
        ->firstOrFail();

    expect($auditLog->user_id)->toBe($context['admin']->id)
        ->and($auditLog->properties['changes']['maximum_marks']['old'])
        ->toBe('100.00')
        ->and((float) $auditLog->properties['changes']['maximum_marks']['new'])
        ->toBe(90.0)
        ->and($auditLog->properties['grades_recalculated'])
        ->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Examination Deletion
|--------------------------------------------------------------------------
*/

it('allows administrators to delete examinations without results', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['admin'])
        ->delete(route('examinations.destroy', $examination));

    $response->assertRedirect(route('examinations.index'));

    $this->assertDatabaseMissing('examinations', [
        'id' => $examination->id,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'examination.deleted',
        'auditable_type' => $examination->getMorphClass(),
        'auditable_id' => $examination->id,
        'user_id' => $context['admin']->id,
    ]);
});

it('prevents staff users from deleting examinations', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $this->actingAs($context['staff'])
        ->delete(route('examinations.destroy', $examination))
        ->assertForbidden();

    $this->assertDatabaseHas('examinations', [
        'id' => $examination->id,
    ]);
});

it('prevents deleting examinations that contain results', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    makeExaminationManagementResult(
        $examination,
        $context['enrollment']
    );

    $response = $this->actingAs($context['admin'])
        ->delete(route('examinations.destroy', $examination));

    $response->assertRedirect(
        route('examinations.show', $examination)
    );

    $this->assertDatabaseHas('examinations', [
        'id' => $examination->id,
    ]);
});

/*
|--------------------------------------------------------------------------
| Examination Result Recording
|--------------------------------------------------------------------------
*/

it('allows administrators to record results for multiple students', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $second = makeExaminationManagementEnrollment(
        $context['academicClass']
    );

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => 90,
                ],
                [
                    'student_enrollment_id' => $second['enrollment']->id,
                    'marks_obtained' => 65,
                ],
            ],
        ]);

    $response->assertRedirect();

    expect($examination->results()->count())->toBe(2);

    $this->assertDatabaseHas('examination_results', [
        'examination_id' => $examination->id,
        'student_enrollment_id' => $context['enrollment']->id,
        'marks_obtained' => '90.00',
        'grade' => 'A',
    ]);

    $this->assertDatabaseHas('examination_results', [
        'examination_id' => $examination->id,
        'student_enrollment_id' => $second['enrollment']->id,
        'marks_obtained' => '65.00',
        'grade' => 'C',
    ]);

    $results = $examination->results()->get();

    expect($results)->toHaveCount(2);

    foreach ($results as $result) {
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'examination.result_created',
            'auditable_type' => $result->getMorphClass(),
            'auditable_id' => $result->id,
            'user_id' => $context['admin']->id,
        ]);

        $auditLog = AuditLog::query()
            ->where('event', 'examination.result_created')
            ->where('auditable_id', $result->id)
            ->firstOrFail();

        expect($auditLog->properties['examination_id'])
            ->toBe($examination->id);

        expect($auditLog->properties['values'])
            ->toHaveKeys(['marks_obtained', 'grade']);
    }
});

it('allows staff users to record examination results', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['staff'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => 75,
                ],
            ],
        ]);

    $response->assertRedirect();

    $this->assertDatabaseHas('examination_results', [
        'examination_id' => $examination->id,
        'student_enrollment_id' => $context['enrollment']->id,
        'grade' => 'B',
    ]);
});

it('updates existing examination results instead of creating duplicates', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $result = makeExaminationManagementResult(
        $examination,
        $context['enrollment']
    );

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => 95,
                ],
            ],
        ]);

    $response->assertRedirect();

    expect($examination->results()->count())->toBe(1);

    $this->assertDatabaseHas('examination_results', [
        'examination_id' => $examination->id,
        'student_enrollment_id' => $context['enrollment']->id,
        'marks_obtained' => '95.00',
        'grade' => 'A',
    ]);

    $auditLog = AuditLog::query()
        ->where('event', 'examination.result_updated')
        ->where('auditable_id', $result->id)
        ->firstOrFail();

    expect($auditLog->user_id)->toBe($context['admin']->id)
        ->and((float) $auditLog->properties['changes']['marks_obtained']['old'])
        ->toBe(75.0)
        ->and((float) $auditLog->properties['changes']['marks_obtained']['new'])
        ->toBe(95.0);
});

it('calculates grades using the configured grading scale', function (
    float $marks,
    string $expectedGrade
): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => $marks,
                ],
            ],
        ])
        ->assertRedirect();

    expect(
        $examination->results()->first()->grade
    )->toBe($expectedGrade);
})->with([
    'grade A' => [90, 'A'],
    'grade B' => [75, 'B'],
    'grade C' => [60, 'C'],
    'grade D' => [45, 'D'],
    'grade F' => [20, 'F'],
]);

it('rejects negative examination marks', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => -5,
                ],
            ],
        ]);

    $response->assertSessionHasErrors('results.0.marks_obtained');

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'examination.result_created',
    ]);
});

it('rejects marks greater than maximum marks', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => 101,
                ],
            ],
        ]);

    $response->assertSessionHasErrors('results.0.marks_obtained');
});

it('requires at least one examination result', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [],
        ]);

    $response->assertSessionHasErrors('results');
});

it('rejects duplicate student enrollments in a single result submission', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => 80,
                ],
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => 90,
                ],
            ],
        ]);

    $response->assertSessionHasErrors('results.1.student_enrollment_id');
});

/*
|--------------------------------------------------------------------------
| Enrollment Eligibility
|--------------------------------------------------------------------------
*/

it('rejects enrollments from a different academic class', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $otherClass = AcademicClass::factory()->create([
        'status' => AcademicClass::STATUS_ACTIVE,
    ]);

    $other = makeExaminationManagementEnrollment($otherClass);

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $other['enrollment']->id,
                    'marks_obtained' => 80,
                ],
            ],
        ]);

    $response->assertSessionHasErrors('results');
});

it('rejects completed enrollments when recording new results', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $context['enrollment']->update([
        'status' => StudentEnrollment::STATUS_COMPLETED,
    ]);

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => 80,
                ],
            ],
        ]);

    $response->assertSessionHasErrors('results');
});

it('rejects withdrawn enrollments when recording new results', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $context['enrollment']->update([
        'status' => StudentEnrollment::STATUS_WITHDRAWN,
    ]);

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => 80,
                ],
            ],
        ]);

    $response->assertSessionHasErrors('results');
});

it('rejects inactive students when recording new results', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $context['student']->update([
        'status' => Student::STATUS_INACTIVE,
    ]);

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => 80,
                ],
            ],
        ]);

    $response->assertSessionHasErrors('results');
});

it('rejects archived students when recording new results', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $context['student']->delete();

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.results.save', $examination), [
            'results' => [
                [
                    'student_enrollment_id' => $context['enrollment']->id,
                    'marks_obtained' => 80,
                ],
            ],
        ]);

    $response->assertSessionHasErrors('results');
});

/*
|--------------------------------------------------------------------------
| Historical Examination Results
|--------------------------------------------------------------------------
*/

it('preserves and displays results for archived students', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    makeExaminationManagementResult(
        $examination,
        $context['enrollment']
    );

    $context['student']->delete();

    $response = $this->actingAs($context['admin'])
        ->get(route('examinations.show', $examination));

    $response->assertOk()
        ->assertSee($context['student']->student_number)
        ->assertSee($context['student']->first_name)
        ->assertSee($context['student']->last_name);
});

it('preserves results for completed enrollments', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    makeExaminationManagementResult(
        $examination,
        $context['enrollment']
    );

    $context['enrollment']->update([
        'status' => StudentEnrollment::STATUS_COMPLETED,
    ]);

    $response = $this->actingAs($context['admin'])
        ->get(route('examinations.show', $examination));

    $response->assertOk()
        ->assertSee($context['student']->student_number);
});

/*
|--------------------------------------------------------------------------
| Examination Result Deletion
|--------------------------------------------------------------------------
*/

it('allows administrators to remove individual results', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $result = makeExaminationManagementResult(
        $examination,
        $context['enrollment']
    );

    $response = $this->actingAs($context['admin'])
        ->delete(route('examination-results.destroy', $result));

    $response->assertRedirect(
        route('examinations.show', $examination)
    );

    $this->assertDatabaseMissing('examination_results', [
        'id' => $result->id,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'examination.result_deleted',
        'auditable_type' => $result->getMorphClass(),
        'auditable_id' => $result->id,
        'user_id' => $context['admin']->id,
    ]);
});

it('prevents staff users from removing individual results', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $result = makeExaminationManagementResult(
        $examination,
        $context['enrollment']
    );

    $this->actingAs($context['staff'])
        ->delete(route('examination-results.destroy', $result))
        ->assertForbidden();

    $this->assertDatabaseHas('examination_results', [
        'id' => $result->id,
    ]);
});

/*
|--------------------------------------------------------------------------
| Database Relationship Protection
|--------------------------------------------------------------------------
*/

it('prevents deletion of an examination with related results at database level', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    makeExaminationManagementResult(
        $examination,
        $context['enrollment']
    );

    expect(fn () => DB::table('examinations')
        ->where('id', $examination->id)
        ->delete()
    )->toThrow(QueryException::class);
});

/*
|--------------------------------------------------------------------------
| Examination Filtering and Pagination
|--------------------------------------------------------------------------
*/

it('filters examinations by examination type', function (): void {
    $context = makeExaminationManagementContext();

    $matching = makeExaminationManagementExamination($context, [
        'exam_type' => Examination::TYPE_QUIZ,
    ]);

    $other = makeExaminationManagementExamination($context, [
        'exam_type' => Examination::TYPE_MIDTERM,
    ]);

    $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'exam_type' => Examination::TYPE_QUIZ,
        ]))
        ->assertOk()
        ->assertViewHas('examinations', function ($examinations) use ($matching, $other): bool {
            return $examinations->contains('id', $matching->id)
                && ! $examinations->contains('id', $other->id);
        });
});

it('filters examinations by teacher class and subject', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    foreach ([
        'teacher_id' => $context['teacher']->id,
        'academic_class_id' => $context['academicClass']->id,
        'subject_id' => $context['subject']->id,
    ] as $filter => $value) {
        $this->actingAs($context['admin'])
            ->get(route('examinations.index', [
                $filter => $value,
            ]))
            ->assertOk()
            ->assertViewHas('examinations', function ($examinations) use ($examination): bool {
                return $examinations->contains('id', $examination->id);
            });
    }
});

it('filters examinations by inclusive exam date range', function (): void {
    $context = makeExaminationManagementContext();

    $before = makeExaminationManagementExamination($context, [
        'exam_date' => '2026-01-09',
    ]);

    $start = makeExaminationManagementExamination($context, [
        'exam_date' => '2026-01-10',
    ]);

    $end = makeExaminationManagementExamination($context, [
        'exam_date' => '2026-01-20',
    ]);

    $after = makeExaminationManagementExamination($context, [
        'exam_date' => '2026-01-21',
    ]);

    $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'exam_from' => '2026-01-10',
            'exam_to' => '2026-01-20',
        ]))
        ->assertOk()
        ->assertViewHas('examinations', function ($examinations) use ($before, $start, $end, $after): bool {
            return ! $examinations->contains('id', $before->id)
                && $examinations->contains('id', $start->id)
                && $examinations->contains('id', $end->id)
                && ! $examinations->contains('id', $after->id);
        });
});

it('combines examination search type relationship and date filters', function (): void {
    $context = makeExaminationManagementContext();

    $matching = makeExaminationManagementExamination($context, [
        'title' => 'UNIQUE FILTER MATCH',
        'exam_type' => Examination::TYPE_QUIZ,
        'exam_date' => '2026-02-15',
    ]);

    $wrongType = makeExaminationManagementExamination($context, [
        'title' => 'UNIQUE FILTER OTHER TYPE',
        'exam_type' => Examination::TYPE_MIDTERM,
        'exam_date' => '2026-02-15',
    ]);

    $wrongDate = makeExaminationManagementExamination($context, [
        'title' => 'UNIQUE FILTER OTHER DATE',
        'exam_type' => Examination::TYPE_QUIZ,
        'exam_date' => '2026-03-15',
    ]);

    $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'search' => 'UNIQUE FILTER',
            'exam_type' => Examination::TYPE_QUIZ,
            'teacher_id' => $context['teacher']->id,
            'academic_class_id' => $context['academicClass']->id,
            'subject_id' => $context['subject']->id,
            'exam_from' => '2026-02-01',
            'exam_to' => '2026-02-28',
        ]))
        ->assertOk()
        ->assertViewHas('examinations', function ($examinations) use ($matching, $wrongType, $wrongDate): bool {
            return $examinations->contains('id', $matching->id)
                && ! $examinations->contains('id', $wrongType->id)
                && ! $examinations->contains('id', $wrongDate->id);
        });
});

it('rejects invalid examination filter values', function (): void {
    $context = makeExaminationManagementContext();

    $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'exam_type' => 'invalid_type',
        ]))
        ->assertSessionHasErrors('exam_type');

    $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'teacher_id' => 999999,
        ]))
        ->assertSessionHasErrors('teacher_id');

    $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'exam_from' => '2026-03-01',
            'exam_to' => '2026-02-01',
        ]))
        ->assertSessionHasErrors('exam_to');
});

it('preserves examination filters during pagination', function (): void {
    $context = makeExaminationManagementContext();

    Examination::factory()
        ->count(12)
        ->create([
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'created_by' => $context['admin']->id,
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => '2026-04-15',
        ]);

    $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'exam_type' => Examination::TYPE_QUIZ,
            'teacher_id' => $context['teacher']->id,
            'page' => 2,
        ]))
        ->assertOk()
        ->assertViewHas('examinations', function ($examinations) use ($context): bool {
            $url = $examinations->url(1);

            return $examinations->total() === 12
                && $examinations->currentPage() === 2
                && str_contains($url, 'exam_type=quiz')
                && str_contains($url, 'teacher_id='.$context['teacher']->id);
        });
});

it('displays historical examinations with archived teaching assignment entities', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context);

    $context['teacher']->delete();
    $context['academicClass']->delete();
    $context['subject']->delete();

    $this->actingAs($context['admin'])
        ->get(route('examinations.index', [
            'teacher_id' => $context['teacher']->id,
            'academic_class_id' => $context['academicClass']->id,
            'subject_id' => $context['subject']->id,
        ]))
        ->assertOk()
        ->assertViewHas('examinations', function ($examinations) use ($examination): bool {
            $record = $examinations->firstWhere('id', $examination->id);

            return $record !== null
                && $record->teachingAssignment->teacher?->id === $examination->teachingAssignment->teacher_id
                && $record->teachingAssignment->academicClass?->id === $examination->teachingAssignment->academic_class_id
                && $record->teachingAssignment->subject?->id === $examination->teachingAssignment->subject_id;
        });
});

/*
|--------------------------------------------------------------------------
| Examination Scheduling
|--------------------------------------------------------------------------
*/

it('allows administrators to create a fully scheduled examination', function (): void {
    $context = makeExaminationManagementContext();

    $year = AcademicYear::factory()->create([
        'year' => now()->year,
        'name' => 'Academic Year '.now()->year,
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'start_date' => now()->startOfMonth()->toDateString(),
        'end_date' => now()->endOfMonth()->toDateString(),
    ]);

    $response = $this->actingAs($context['admin'])
        ->post(route('examinations.store'), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'academic_term_id' => $term->id,
            'title' => 'Scheduled Mathematics Examination',
            'exam_type' => Examination::TYPE_TERM_EXAMINATION,
            'exam_date' => now()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'maximum_marks' => 100,
            'pass_marks' => 40,
        ]);

    $response->assertSessionHasNoErrors();
    $response->assertRedirect();

    $this->assertDatabaseHas('examinations', [
        'title' => 'Scheduled Mathematics Examination',
        'academic_term_id' => $term->id,
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
    ]);
});

it('rejects overlapping scheduled examinations through HTTP', function (): void {
    $context = makeExaminationManagementContext();

    $year = AcademicYear::factory()->create([
        'year' => now()->year,
        'name' => 'Academic Year '.now()->year,
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'start_date' => now()->startOfMonth()->toDateString(),
        'end_date' => now()->endOfMonth()->toDateString(),
    ]);

    $base = [
        'teaching_assignment_id' => $context['teachingAssignment']->id,
        'academic_term_id' => $term->id,
        'exam_type' => Examination::TYPE_TERM_EXAMINATION,
        'exam_date' => now()->toDateString(),
        'maximum_marks' => 100,
        'pass_marks' => 40,
    ];

    $this->actingAs($context['admin'])
        ->post(route('examinations.store'), [
            ...$base,
            'title' => 'First Scheduled Examination',
            'start_time' => '09:00',
            'end_time' => '11:00',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($context['admin'])
        ->from(route('examinations.create'))
        ->post(route('examinations.store'), [
            ...$base,
            'title' => 'Overlapping Scheduled Examination',
            'start_time' => '10:00',
            'end_time' => '12:00',
        ])
        ->assertSessionHasErrors('start_time');

    expect(
        Examination::query()
            ->whereIn('title', [
                'First Scheduled Examination',
                'Overlapping Scheduled Examination',
            ])
            ->count()
    )->toBe(1);
});

it('preserves examination scheduling when an edit omits scheduling fields', function (): void {
    $context = makeExaminationManagementContext();

    $classYear = (int) ($context['academicClass']->academic_year ?? now()->year);

    $year = AcademicYear::factory()->create([
        'year' => $classYear,
        'name' => 'Academic Year '.$classYear,
        'start_date' => sprintf('%d-01-01', $classYear),
        'end_date' => sprintf('%d-12-31', $classYear),
    ]);

    $termStart = sprintf('%d-03-01', $classYear);
    $termEnd = sprintf('%d-06-30', $classYear);
    $examDate = sprintf('%d-04-15', $classYear);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'start_date' => $termStart,
        'end_date' => $termEnd,
    ]);

    $examination = makeExaminationManagementExamination(
        $context,
        [
            'academic_term_id' => $term->id,
            'exam_date' => $examDate,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]
    );

    $response = $this->actingAs($context['admin'])
        ->put(route('examinations.update', $examination), [
            'teaching_assignment_id' => $context['teachingAssignment']->id,
            'title' => 'Updated Examination Title',
            'exam_type' => $examination->exam_type,
            'exam_date' => $examDate,
            'maximum_marks' => 100,
            'pass_marks' => 40,
        ]);

    $response->assertSessionHasNoErrors();
    $response->assertRedirect();

    $saved = $examination->fresh();

    expect($saved->title)->toBe('Updated Examination Title')
        ->and($saved->academic_term_id)->toBe($term->id)
        ->and($saved->exam_date->toDateString())->toBe($examDate)
        ->and($saved->start_time)->toBe('09:00:00')
        ->and($saved->end_time)->toBe('11:00:00');
});

it('displays academic term and time inputs when creating examinations', function (): void {
    $context = makeExaminationManagementContext();

    $this->actingAs($context['admin'])
        ->get(route('examinations.create'))
        ->assertOk()
        ->assertSee('name="academic_term_id"', false)
        ->assertSee('name="start_time"', false)
        ->assertSee('name="end_time"', false);
});

it('preserves examination scheduling values on the edit form', function (): void {
    $context = makeExaminationManagementContext();

    $year = AcademicYear::factory()->create([
        'year' => now()->year,
        'name' => 'Academic Year '.now()->year,
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'start_date' => now()->startOfMonth()->toDateString(),
        'end_date' => now()->endOfMonth()->toDateString(),
    ]);

    $examination = makeExaminationManagementExamination($context, [
        'academic_term_id' => $term->id,
        'exam_date' => now()->toDateString(),
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
    ]);

    $this->actingAs($context['admin'])
        ->get(route('examinations.edit', $examination))
        ->assertOk()
        ->assertSee('name="academic_term_id"', false)
        ->assertSee('value="09:00"', false)
        ->assertSee('value="11:00"', false)
        ->assertSee($term->name);
});

it('displays examination scheduling details', function (): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination($context, [
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
    ]);

    $this->actingAs($context['admin'])
        ->get(route('examinations.show', $examination))
        ->assertOk()
        ->assertSee('Academic Term')
        ->assertSee('Start Time')
        ->assertSee('End Time')
        ->assertSee('09:00')
        ->assertSee('11:00');
});

it('rejects mixed examination result batches without modifying existing results', function (
    string $actorRole
): void {
    $context = makeExaminationManagementContext();

    $examination = makeExaminationManagementExamination(
        $context
    );

    $otherClass = AcademicClass::factory()->create();

    $unrelated = makeExaminationManagementEnrollment(
        $otherClass
    );

    $valid = makeExaminationManagementEnrollment(
        $context['academicClass']
    );

    $existingResult = makeExaminationManagementResult(
        $examination,
        $context['enrollment'],
        [
            'marks_obtained' => '75.00',
            'remarks' => 'Original examination remarks.',
        ]
    );

    $originalAttributes = $existingResult
        ->fresh()
        ->getRawOriginal();

    $originalAuditCount = AuditLog::query()->count();

    $this->actingAs($context[$actorRole])
        ->put(
            route('examinations.results.save', $examination),
            [
                'results' => [
                    [
                        'student_enrollment_id' => $context['enrollment']->id,
                        'marks_obtained' => 95,
                        'remarks' => 'Attempted modification.',
                    ],
                    [
                        'student_enrollment_id' => $valid['enrollment']->id,
                        'marks_obtained' => 80,
                    ],
                    [
                        'student_enrollment_id' => $unrelated['enrollment']->id,
                        'marks_obtained' => 85,
                    ],
                ],
            ]
        )
        ->assertSessionHasErrors('results');

    $persistedResult = $existingResult->fresh();

    expect($persistedResult)->not->toBeNull();

    $currentAttributes = $persistedResult->getRawOriginal();

    ksort($originalAttributes);
    ksort($currentAttributes);

    expect($currentAttributes)
        ->toBe($originalAttributes);

    $this->assertDatabaseCount('examination_results', 1);

    $this->assertDatabaseMissing('examination_results', [
        'examination_id' => $examination->id,
        'student_enrollment_id' => $valid['enrollment']->id,
    ]);

    $this->assertDatabaseMissing('examination_results', [
        'examination_id' => $examination->id,
        'student_enrollment_id' => $unrelated['enrollment']->id,
    ]);

    expect(AuditLog::query()->count())
        ->toBe($originalAuditCount);
})->with([
    'administrator' => ['admin'],
    'staff' => ['staff'],
]);
