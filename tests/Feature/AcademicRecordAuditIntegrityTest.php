<?php

use App\Models\AcademicClass;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Examination;
use App\Models\ExaminationResult;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicAuditActorProbe;

function academicIntegrityContext(bool $exam, User $admin): array
{
    $class = AcademicClass::factory()->create(['status' => AcademicClass::STATUS_ACTIVE]);
    $assignment = TeachingAssignment::factory()->create([
        'academic_class_id' => $class->id,
        'teacher_id' => Teacher::factory()->create(['status' => Teacher::STATUS_ACTIVE])->id,
        'subject_id' => Subject::factory()->create(['status' => Subject::STATUS_ACTIVE])->id,
    ]);
    $attributes = ['teaching_assignment_id' => $assignment->id, 'created_by' => $admin->id];
    $parent = $exam
        ? Examination::factory()->create([...$attributes, 'maximum_marks' => '100.00', 'pass_marks' => '40.00'])
        : AttendanceSession::factory()->create([...$attributes, 'attendance_date' => now()->toDateString()]);

    $rows = [];

    foreach (['updated', 'created'] as $action) {
        $enrollment = StudentEnrollment::factory()->create([
            'academic_class_id' => $class->id,
            'student_id' => Student::factory()->create(['status' => Student::STATUS_ACTIVE])->id,
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ]);
        $rows[$action] = [
            'student_enrollment_id' => $enrollment->id,
            'remarks' => 'Confidential '.$action.' remark',
            ...($exam ? ['marks_obtained' => '90.00'] : ['status' => 'present']),
        ];
    }

    $relation = $exam ? $parent->results() : $parent->studentAttendances();
    $original = $relation->create([
        'student_enrollment_id' => $rows['updated']['student_enrollment_id'],
        'remarks' => 'Original confidential remark',
        ...($exam ? ['marks_obtained' => '75.50', 'grade' => 'B'] : ['status' => 'late']),
    ])->refresh();
    $event = $exam ? 'examination.result_' : 'attendance.record_';

    AuditLog::create([
        'event' => $event.'created',
        'user_id' => $admin->id,
        'auditable_type' => $original->getMorphClass(),
        'auditable_id' => $original->id,
        'properties' => ['changed_fields' => $exam ? ['marks_obtained', 'grade'] : ['status']],
        'created_at' => now()->subMonth(),
    ]);

    return [
        'rows' => $rows,
        'original' => $original,
        'prefix' => $event,
        'key' => $exam ? 'results' : 'attendances',
        'url' => route($exam ? 'examinations.results.save' : 'attendance-sessions.student-attendances.save', $parent),
    ];
}

function academicIntegritySnapshot(ExaminationResult|StudentAttendance $record): array
{
    $snapshot = [];

    foreach ([$record->getTable(), 'audit_logs'] as $table) {
        $snapshot[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    return $snapshot;
}

it('rolls back the entire academic operation at the selected failure point', function (
    string $module,
    string $action,
    string $failure
): void {
    $exam = $module === 'examination';
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($admin);
    $context = academicIntegrityContext($exam, $admin);
    $original = $context['original'];
    $before = academicIntegritySnapshot($original);
    $model = $original::class;
    $event = $context['prefix'].$action;
    $first = $action === 'created' ? 'updated' : 'created';
    $cancelled = false;
    $attempted = false;
    $inserted = false;
    $earlierWrite = false;
    $observed = false;

    if ($failure === 'business') {
        $hook = match ($action) {
            'created' => 'creating',
            'updated' => 'updating',
            'deleted' => 'deleting',
        };

        $model::$hook(function () use (&$cancelled): bool {
            $cancelled = true;

            return false;
        });
    }

    AuditLog::creating(function (AuditLog $entry) use (
        $event,
        $model,
        $action,
        $admin,
        $context,
        $failure,
        &$attempted,
        &$observed
    ): bool {
        if ($entry->event !== $event) {
            return true;
        }

        $attempted = true;
        $stored = $model::query()->find($entry->auditable_id);
        $observed = $entry->user_id === $admin->id
            && $entry->auditable_type === $context['original']->getMorphClass()
            && ($action === 'deleted'
                ? $stored === null && $entry->auditable_id === $context['original']->id
                : $stored?->remarks === $context['rows'][$action]['remarks']);

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $entry) use (
        $context,
        $first,
        $model,
        $event,
        $failure,
        &$earlierWrite,
        &$inserted
    ): void {
        if ($entry->event === $context['prefix'].$first) {
            $stored = $model::query()->find($entry->auditable_id);
            $earlierWrite = $stored?->remarks === $context['rows'][$first]['remarks']
                && AuditLog::query()->whereKey($entry->id)->exists();
        }

        if ($entry->event === $event && $failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($entry->id)->exists();

            throw new RuntimeException('Simulated academic audit failure.');
        }
    });

    if ($action === 'deleted') {
        $response = $this->delete(route($exam ? 'examination-results.destroy' : 'student-attendances.destroy', $original));
    } else {
        $response = $this->put($context['url'], [
            $context['key'] => [$context['rows'][$first], $context['rows'][$action]],
        ]);
    }

    expect($earlierWrite)->toBe($action !== 'deleted')
        ->and($cancelled)->toBe($failure === 'business')
        ->and($attempted)->toBe($failure !== 'business')
        ->and($observed)->toBe($failure !== 'business')
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(academicIntegritySnapshot($original))->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['examination', 'attendance'])
    ->with(['created', 'updated', 'deleted'])
    ->with(['business', 'audit cancellation', 'after insert']);

it('rejects an invalid second academic row without changing records or history', function (string $module): void {
    $exam = $module === 'examination';
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($admin);
    $context = academicIntegrityContext($exam, $admin);
    $before = academicIntegritySnapshot($context['original']);
    $field = $exam ? 'marks_obtained' : 'status';
    $invalid = $context['rows']['created'];
    $invalid[$field] = $exam ? 101 : 'unknown';

    $this->put($context['url'], [
        $context['key'] => [$context['rows']['updated'], $invalid],
    ])->assertSessionHasErrors($context['key'].'.1.'.$field)->assertSessionMissing('success');

    expect(academicIntegritySnapshot($context['original']))->toBe($before);
})->with(['examination', 'attendance']);

it('links each mixed academic write to one new private audit entry', function (string $module): void {
    $exam = $module === 'examination';
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($admin);
    $context = academicIntegrityContext($exam, $admin);
    $original = $context['original'];
    $history = AuditLog::query()->where('event', $context['prefix'].'created')->sole();
    $snapshot = $history->getRawOriginal();

    $this->put($context['url'], [
        $context['key'] => array_values($context['rows']),
    ])->assertSessionHasNoErrors()->assertSessionHas('success');

    expect($history->refresh()->getRawOriginal())->toBe($snapshot);

    foreach ($context['rows'] as $action => $row) {
        $stored = $original->newQuery()->where('student_enrollment_id', $row['student_enrollment_id'])->sole();
        $entry = AuditLog::query()->where('event', $context['prefix'].$action)->where('id', '>', $history->id)->sole();

        expect($stored->remarks)->toBe($row['remarks'])
            ->and($entry->user_id)->toBe($admin->id)
            ->and($entry->auditable_type)->toBe($stored->getMorphClass())
            ->and($entry->auditable_id)->toBe($stored->id)
            ->and(json_encode($entry->properties, JSON_THROW_ON_ERROR))->not->toContain('Confidential', 'Original confidential');

        if ($exam) {
            expect($stored->marks_obtained)->toBe('90.00')->and($stored->grade)->toBe('A');
        } else {
            expect($stored->status)->toBe('present');
        }
    }
})->with(['examination', 'attendance']);

it('preserves academic actor attribution throughout mixed results and attendance writes', function (
    string $module,
    string $state
): void {
    $exam = $module === 'examination';
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($admin, 'web');
    $context = academicIntegrityContext($exam, $admin);
    $original = $context['original'];
    $model = $original::class;
    $probe = new AcademicAuditActorProbe($admin, $state);
    // The existing record is processed first; the second write must keep the same actor.
    $probe->watch($model, 'updated');

    $this->put($context['url'], [
        ...$probe->input(),
        $context['key'] => array_values($context['rows']),
    ])->assertSessionHasNoErrors()->assertSessionHas('success');

    $expected = [];

    foreach ($context['rows'] as $action => $row) {
        $stored = $model::query()->where('student_enrollment_id', $row['student_enrollment_id'])->sole();
        expect($stored->remarks)->toBe($row['remarks']);

        if ($exam) {
            expect($stored->marks_obtained)->toBe('90.00')->and($stored->grade)->toBe('A');
        } else {
            expect($stored->status)->toBe('present');
        }

        $expected[] = [$context['prefix'].$action, $stored];
    }

    $probe->assertEntries($expected);
})->with(['examination', 'attendance'])->with(['unchanged', 'replaced', 'cleared']);

it('preserves academic actor attribution during academic record deletion', function (
    string $module,
    string $state
): void {
    $exam = $module === 'examination';
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($admin, 'web');
    $context = academicIntegrityContext($exam, $admin);
    $original = $context['original'];
    $probe = new AcademicAuditActorProbe($admin, $state);
    $probe->watch($original::class, 'deleted');

    $this->delete(route($exam ? 'examination-results.destroy' : 'student-attendances.destroy', $original), $probe->input())
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

    $this->assertModelMissing($original);
    $probe->assertEntries([[$context['prefix'].'deleted', $original]]);
})->with(['examination', 'attendance'])->with(['unchanged', 'replaced', 'cleared']);
