<?php

use App\Models\AcademicClass;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Examination;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\TimetableEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicAuditActorProbe;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($this->admin);
    $class = AcademicClass::factory()->create(['status' => AcademicClass::STATUS_ACTIVE]);
    $subject = Subject::factory()->create(['status' => Subject::STATUS_ACTIVE]);
    $class->subjects()->attach($subject->id);
    $this->assignmentData = [
        'teacher_id' => Teacher::factory()->create(['status' => Teacher::STATUS_ACTIVE])->id,
        'academic_class_id' => $class->id,
        'subject_id' => $subject->id,
    ];
    $this->replacementData = [
        ...$this->assignmentData,
        'teacher_id' => Teacher::factory()->create(['status' => Teacher::STATUS_ACTIVE])->id,
    ];
    AuditLog::create([
        'event' => 'teaching_assignment.created',
        'user_id' => $this->admin->id,
        'properties' => $this->assignmentData,
        'created_at' => now()->subYear(),
    ]);
});

function teachingAssignmentAuditSnapshot(): array
{
    $state = [];

    foreach (['teaching_assignments', 'timetable_entries', 'examinations', 'attendance_sessions', 'audit_logs'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    $state['links'] = DB::table('academic_class_subject')->orderBy('academic_class_id')->orderBy('subject_id')
        ->get()->map(fn (object $row): array => (array) $row)->all();

    return $state;
}

it('stops cancelled teaching assignment writes and rolls back audit failures', function (
    string $action,
    string $failure
): void {
    $target = $action === 'created' ? null : TeachingAssignment::create($this->assignmentData);
    $before = teachingAssignmentAuditSnapshot();
    $level = DB::transactionLevel();
    $cancelled = false;
    $attempted = false;
    $observed = false;
    $inserted = false;

    if ($failure === 'business') {
        $hook = match ($action) {
            'created' => 'creating',
            'updated' => 'updating',
            'deleted' => 'deleting',
        };

        TeachingAssignment::$hook(function () use (&$cancelled): bool {
            $cancelled = true;

            return false;
        });
    }

    AuditLog::creating(function (AuditLog $entry) use (
        $action,
        $target,
        $failure,
        $level,
        &$attempted,
        &$observed
    ): bool {
        $attempted = true;
        $stored = TeachingAssignment::query()->find($entry->auditable_id);
        $expected = $action === 'updated' ? $this->replacementData : $this->assignmentData;
        $observed = DB::transactionLevel() > $level
            && $entry->event === 'teaching_assignment.'.$action
            && $entry->user_id === $this->admin->id
            && $entry->auditable_type === (new TeachingAssignment)->getMorphClass()
            && $entry->auditable_id !== null
            && ($target === null || $entry->auditable_id === $target->id)
            && ($action === 'deleted' ? $stored === null : $stored?->only(array_keys($expected)) === $expected);

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $entry) use ($failure, &$inserted): void {
        if ($failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($entry->id)->exists();

            throw new RuntimeException('Simulated teaching assignment audit failure.');
        }
    });

    $response = match ($action) {
        'created' => $this->post(route('teaching-assignments.store'), $this->assignmentData),
        'updated' => $this->put(route('teaching-assignments.update', $target), $this->replacementData),
        'deleted' => $this->delete(route('teaching-assignments.destroy', $target)),
    };

    expect($cancelled)->toBe($failure === 'business')
        ->and($attempted)->toBe($failure !== 'business')
        ->and($observed)->toBe($failure !== 'business')
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(teachingAssignmentAuditSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['created', 'updated', 'deleted'])
    ->with(['business', 'audit cancellation', 'after insert']);

it('records one attributable teaching assignment event with the persisted relationship changes', function (
    string $action
): void {
    $target = $action === 'created' ? null : TeachingAssignment::create($this->assignmentData);
    $lastId = AuditLog::query()->max('id');

    $response = match ($action) {
        'created' => $this->post(route('teaching-assignments.store'), $this->assignmentData),
        'updated' => $this->put(route('teaching-assignments.update', $target), $this->replacementData),
        'deleted' => $this->delete(route('teaching-assignments.destroy', $target)),
    };

    $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
    $entry = AuditLog::query()->where('id', '>', $lastId)->sole();
    $target ??= TeachingAssignment::query()->sole();
    $expected = match ($action) {
        'created' => $this->assignmentData,
        'updated' => [
            'changed_fields' => ['teacher_id'],
            'changes' => [
                'teacher_id' => [
                    'old' => $this->assignmentData['teacher_id'],
                    'new' => $this->replacementData['teacher_id'],
                ],
            ],
        ],
        'deleted' => [...$this->assignmentData, 'changed_fields' => ['deleted']],
    };

    expect($entry->event)->toBe('teaching_assignment.'.$action)
        ->and($entry->user_id)->toBe($this->admin->id)
        ->and($entry->auditable_type)->toBe($target->getMorphClass())
        ->and($entry->auditable_id)->toBe($target->id)
        ->and($entry->properties)->toEqual($expected);

    if ($action === 'deleted') {
        $this->assertDatabaseMissing('teaching_assignments', ['id' => $target->id]);
    } else {
        $data = $action === 'updated' ? $this->replacementData : $this->assignmentData;
        $this->assertDatabaseHas('teaching_assignments', ['id' => $target->id, ...$data]);
    }
})->with(['created', 'updated', 'deleted']);

it('preserves referenced teaching assignments without attempting a write or audit', function (
    string $reference,
    string $action
): void {
    $target = TeachingAssignment::create($this->assignmentData);
    $model = match ($reference) {
        'lesson' => TimetableEntry::class,
        'examination' => Examination::class,
        'attendance' => AttendanceSession::class,
    };
    $model::factory()->create([
        'teaching_assignment_id' => $target->id,
        'created_by' => $this->admin->id,
    ]);
    $before = teachingAssignmentAuditSnapshot();
    $attempted = false;
    $observe = function () use (&$attempted): void {
        $attempted = true;
    };
    TeachingAssignment::updating($observe);
    TeachingAssignment::deleting($observe);
    AuditLog::creating($observe);

    $response = $action === 'update'
        ? $this->put(route('teaching-assignments.update', $target), $this->replacementData)
        : $this->delete(route('teaching-assignments.destroy', $target));

    expect($attempted)->toBeFalse()
        ->and(teachingAssignmentAuditSnapshot())->toBe($before);
    $response->assertRedirect()
        ->assertSessionHasErrors($action === 'update' ? 'teacher_id' : 'teaching_assignment_id')
        ->assertSessionMissing('success');
})->with(['lesson', 'examination', 'attendance'])
    ->with(['update', 'delete']);

it('accepts an unchanged assignment with attendance history without writing or auditing', function (): void {
    $target = TeachingAssignment::create($this->assignmentData);
    AttendanceSession::factory()->forTeachingAssignment($target)->create(['created_by' => $this->admin->id]);
    $before = teachingAssignmentAuditSnapshot();

    $this->put(route('teaching-assignments.update', $target), $this->assignmentData)
        ->assertRedirect(route('teaching-assignments.show', $target))
        ->assertSessionHasNoErrors();

    expect(teachingAssignmentAuditSnapshot())->toBe($before);
});

it('preserves academic actor attribution across teaching assignment writes', function (
    string $action,
    string $state
): void {
    $target = $action === 'created' ? null : TeachingAssignment::create($this->assignmentData);
    $probe = new AcademicAuditActorProbe($this->admin, $state);
    $probe->watch(TeachingAssignment::class, $action);

    $response = match ($action) {
        'created' => $this->post(route('teaching-assignments.store'), [...$this->assignmentData, ...$probe->input()]),
        'updated' => $this->put(route('teaching-assignments.update', $target), [...$this->replacementData, ...$probe->input()]),
        'deleted' => $this->delete(route('teaching-assignments.destroy', $target), $probe->input()),
    };

    $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
    $target ??= TeachingAssignment::query()->sole();

    if ($action === 'deleted') {
        $this->assertModelMissing($target);
    } else {
        $expected = $action === 'updated' ? $this->replacementData : $this->assignmentData;
        expect($target->refresh()->only(array_keys($expected)))->toBe($expected);
    }

    $probe->assertEntries([['teaching_assignment.'.$action, $target]]);
})->with(['created', 'updated', 'deleted'])->with(['unchanged', 'replaced', 'cleared']);
