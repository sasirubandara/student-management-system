<?php

use App\Models\AcademicClass;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Examination;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\AuditLogger;

it('retains only event-specific academic history when callers include private data', function (
    string $event,
    array $expected
): void {
    $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $private = 'Confidential student comment';
    $properties = $expected;
    $properties['remarks'] = $private;
    $properties['student'] = ['email' => 'private@example.org'];
    $properties['changed_fields'][] = $private;
    $properties['changed_fields'][] = ['note' => $private];
    $properties['changed_fields'][] = $expected['changed_fields'][0];
    $properties['values']['remarks'] = $private;
    $properties['changes']['remarks'] = ['old' => $private, 'new' => $private];

    foreach (array_keys($expected['changes'] ?? []) as $field) {
        $properties['changes'][$field]['comment'] = $private;
    }

    $entry = app(AuditLogger::class)->record($event, properties: $properties, actor: $actor);

    expect($entry->refresh()->user_id)->toBe($actor->id)
        ->and($entry->properties)->toEqual($expected);
})->with([
    'initial result' => ['examination.result_created', [
        'examination_id' => 12,
        'student_enrollment_id' => 34,
        'changed_fields' => ['marks_obtained', 'grade', 'remarks'],
        'values' => ['marks_obtained' => '75.50', 'grade' => 'B'],
    ]],
    'corrected result' => ['examination.result_updated', [
        'examination_id' => 12,
        'student_enrollment_id' => 34,
        'changed_fields' => ['marks_obtained', 'grade', 'remarks'],
        'changes' => [
            'marks_obtained' => ['old' => '75.50', 'new' => '90.00'],
            'grade' => ['old' => 'B', 'new' => 'A'],
        ],
    ]],
    'deleted result' => ['examination.result_deleted', [
        'examination_id' => 12,
        'student_enrollment_id' => 34,
        'changed_fields' => ['deleted'],
        'values' => ['marks_obtained' => '0.00', 'grade' => 'F'],
    ]],
    'initial attendance' => ['attendance.record_created', ['changed_fields' => ['status']]],
    'corrected attendance' => ['attendance.record_updated', [
        'changed_fields' => ['status', 'remarks'],
        'changes' => ['status' => ['old' => 'absent', 'new' => 'excused']],
    ]],
    'deleted attendance' => ['attendance.record_deleted', ['changed_fields' => ['deleted']]],
]);

it('discards private text in academic value slots and incomplete transitions', function (
    string $event,
    array $extra,
    array $safe
): void {
    $entry = app(AuditLogger::class)->record($event, properties: [...$safe, ...$extra]);

    expect($entry->refresh()->properties)->toEqual($safe);
})->with([
    'invalid identifiers' => ['examination.result_updated', [
        'examination_id' => 'private@example.org',
        'student_enrollment_id' => ['notes' => 'Private details'],
    ], ['changed_fields' => ['remarks']]],
    'invalid result values' => ['examination.result_created', [
        'values' => ['marks_obtained' => 'Private comment', 'grade' => 'private@example.org'],
    ], ['changed_fields' => ['marks_obtained', 'grade']]],
    'invalid result transitions' => ['examination.result_updated', [
        'changes' => [
            'marks_obtained' => ['old' => '70.00', 'new' => ['notes' => 'Private']],
            'grade' => ['old' => 'Private comment', 'new' => 'A'],
        ],
    ], ['changed_fields' => ['marks_obtained', 'grade']]],
    'invalid attendance transition' => ['attendance.record_updated', [
        'changes' => ['status' => ['old' => 'late', 'new' => 'Private explanation']],
    ], ['changed_fields' => ['status']]],
]);

it('keeps remarks in the academic record and preserves the exact audit history', function (
    string $module,
    string $operation
): void {
    $exam = $module === 'examination';
    $actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($actor);
    $class = AcademicClass::factory()->create(['status' => AcademicClass::STATUS_ACTIVE]);
    $assignment = TeachingAssignment::factory()->create([
        'academic_class_id' => $class->id,
        'teacher_id' => Teacher::factory()->create(['status' => Teacher::STATUS_ACTIVE])->id,
        'subject_id' => Subject::factory()->create(['status' => Subject::STATUS_ACTIVE])->id,
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'academic_class_id' => $class->id,
        'student_id' => Student::factory()->create(['status' => Student::STATUS_ACTIVE])->id,
        'status' => StudentEnrollment::STATUS_ACTIVE,
    ]);
    $attributes = ['teaching_assignment_id' => $assignment->id, 'created_by' => $actor->id];

    if ($exam) {
        $parent = Examination::factory()->create([...$attributes, 'maximum_marks' => '100.00', 'pass_marks' => '40.00']);
        $url = route('examinations.results.save', $parent);
        $prefix = 'examination.result_';
        $expected = ['examination_id' => $parent->id, 'student_enrollment_id' => $enrollment->id];
    } else {
        $parent = AttendanceSession::factory()->create([...$attributes, 'attendance_date' => now()->toDateString()]);
        $url = route('attendance-sessions.student-attendances.save', $parent);
        $prefix = 'attendance.record_';
        $expected = [];
    }

    $key = $exam ? 'results' : 'attendances';
    $initial = [
        'student_enrollment_id' => $enrollment->id,
        'remarks' => 'Original confidential remark',
        ...($exam ? ['marks_obtained' => '75.50'] : ['status' => 'late']),
    ];
    $this->put($url, [$key => [$initial]])->assertSessionHasNoErrors()->assertRedirect();
    $record = $exam ? $parent->results()->sole() : $parent->studentAttendances()->sole();
    expect($record->remarks)->toBe($initial['remarks']);

    if ($operation === 'created' || $operation === 'deleted') {
        if ($exam) {
            $expected['values'] = ['marks_obtained' => '75.50', 'grade' => 'B'];
        }

        if ($operation === 'deleted') {
            $this->delete(route($exam ? 'examination-results.destroy' : 'student-attendances.destroy', $record))
                ->assertSessionHasNoErrors()
                ->assertRedirect();
            $this->assertModelMissing($record);
            $expected['changed_fields'] = ['deleted'];
        } else {
            $expected['changed_fields'] = $exam ? ['marks_obtained', 'grade', 'remarks'] : ['status'];
        }
    } else {
        $revised = [...$initial, 'remarks' => 'Revised confidential remark'];
        $expected['changed_fields'] = ['remarks'];

        if ($operation === 'updated') {
            if ($exam) {
                $revised['marks_obtained'] = '90.00';
                $expected['changed_fields'] = ['marks_obtained', 'grade', 'remarks'];
                $expected['changes'] = [
                    'marks_obtained' => ['old' => '75.50', 'new' => '90.00'],
                    'grade' => ['old' => 'B', 'new' => 'A'],
                ];
            } else {
                $revised['status'] = 'present';
                $expected['changed_fields'] = ['status', 'remarks'];
                $expected['changes'] = ['status' => ['old' => 'late', 'new' => 'present']];
            }
        }

        $this->put($url, [$key => [$revised]])->assertSessionHasNoErrors()->assertRedirect();
        expect($record->refresh()->remarks)->toBe($revised['remarks']);
    }

    $event = $prefix.($operation === 'remarks only' ? 'updated' : $operation);
    $entry = AuditLog::query()->where('event', $event)->sole();

    expect($entry->user_id)->toBe($actor->id)
        ->and($entry->auditable_type)->toBe($record->getMorphClass())
        ->and($entry->auditable_id)->toBe($record->getKey())
        ->and($entry->ip_address)->toBeNull()
        ->and($entry->user_agent)->toBeNull()
        ->and($entry->properties)->toEqual($expected);
})->with(['examination', 'attendance'])->with(['created', 'updated', 'remarks only', 'deleted']);
