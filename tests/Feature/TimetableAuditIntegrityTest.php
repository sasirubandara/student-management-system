<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\Timetables\TimetableSchedulingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\AcademicAuditActorProbe;

beforeEach(function (): void {
    $this->actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]));
    $year = AcademicYear::factory()->create([
        'year' => 2035,
        'name' => 'Timetable Audit 2035',
        'start_date' => '2035-01-01',
        'end_date' => '2035-12-31',
    ]);
    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'term_number' => 1,
        'start_date' => '2035-01-01',
        'end_date' => '2035-04-30',
    ]);
    $this->assignment = timetableAuditAssignment();
    $this->schedule = app(TimetableSchedulingService::class);
    $this->period = [
        'academic_term_id' => $term->id,
        'teaching_assignment_id' => $this->assignment->id,
        'day_of_week' => 1,
        'start_time' => '08:00',
        'end_time' => '08:45',
    ];
    $this->original = $this->schedule->create($this->period, $this->actor);
});

function timetableAuditAssignment(?int $teacherId = null, ?int $classId = null): TeachingAssignment
{
    return TeachingAssignment::factory()->create([
        'teacher_id' => $teacherId ?? Teacher::factory()->create(['status' => Teacher::STATUS_ACTIVE])->id,
        'academic_class_id' => $classId ?? AcademicClass::factory()->create([
            'academic_year' => 2035,
            'status' => AcademicClass::STATUS_ACTIVE,
        ])->id,
        'subject_id' => Subject::factory()->create(['status' => Subject::STATUS_ACTIVE])->id,
    ]);
}

function timetableAuditSnapshot(): array
{
    $state = [];

    foreach (['timetable_entries', 'teaching_assignments', 'audit_logs', 'timetable_locks'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    return $state;
}

it('stops cancelled timetable writes and restores the schedule after audit failures', function (
    string $action,
    string $failure
): void {
    $before = timetableAuditSnapshot();
    $level = DB::transactionLevel();
    $period = [...$this->period, 'day_of_week' => 2];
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

        TimetableEntry::$hook(function () use (&$cancelled): bool {
            $cancelled = true;

            return false;
        });
    }

    AuditLog::creating(function (AuditLog $audit) use (
        $action,
        $failure,
        $level,
        &$attempted,
        &$observed
    ): bool {
        $attempted = true;
        $stored = TimetableEntry::query()->find($audit->auditable_id);
        $observed = DB::transactionLevel() > $level
            && $audit->event === 'timetable.entry.'.$action
            && $audit->user_id === $this->actor->id
            && $audit->auditable_type === $this->original->getMorphClass()
            && $audit->auditable_id !== null
            && ($action === 'created') === ($audit->auditable_id !== $this->original->id)
            && ($action === 'deleted' ? $stored === null : $stored?->day_of_week === 2);

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $audit) use ($failure, &$inserted): void {
        if ($failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($audit->id)->exists();

            throw new RuntimeException('Simulated timetable audit failure.');
        }
    });

    $error = null;

    try {
        match ($action) {
            'created' => $this->schedule->create($period, $this->actor),
            'updated' => $this->schedule->update($this->original, $period, $this->actor),
            'deleted' => $this->schedule->delete($this->original, $this->actor),
        };
    } catch (RuntimeException $exception) {
        $error = $exception;
    }

    expect($cancelled)->toBe($failure === 'business')
        ->and($attempted)->toBe($failure !== 'business')
        ->and($observed)->toBe($failure !== 'business')
        ->and($inserted)->toBe($failure === 'after insert')
        ->and($error)->toBeInstanceOf(RuntimeException::class)
        ->and($error)->not->toBeInstanceOf(PDOException::class)
        ->and(DB::transactionLevel())->toBe($level)
        ->and(timetableAuditSnapshot())->toBe($before);
})->with(['created', 'updated', 'deleted'])
    ->with(['business', 'audit cancellation', 'after insert']);

it('rejects a timetable collision before writing either the lesson or its audit', function (
    string $resource,
    string $action
): void {
    $other = $resource === 'teacher'
        ? timetableAuditAssignment(teacherId: $this->assignment->teacher_id)
        : timetableAuditAssignment(classId: $this->assignment->academic_class_id);
    $overlap = [
        ...$this->period,
        'teaching_assignment_id' => $other->id,
        'start_time' => '08:44',
        'end_time' => '09:30',
    ];
    $target = $action === 'update'
        ? $this->schedule->create([...$overlap, 'day_of_week' => 2], $this->actor)
        : null;
    $before = timetableAuditSnapshot();
    $level = DB::transactionLevel();
    $attempted = false;
    $observe = function () use (&$attempted): void {
        $attempted = true;
    };
    TimetableEntry::saving($observe);
    AuditLog::creating($observe);

    $errors = [];

    try {
        if ($target === null) {
            $this->schedule->create($overlap, $this->actor);
        } else {
            $this->schedule->update($target, $overlap, $this->actor);
        }
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect(array_keys($errors))->toBe(['start_time'])
        ->and($attempted)->toBeFalse()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(timetableAuditSnapshot())->toBe($before);
})->with(['teacher', 'class'])
    ->with(['create', 'update']);

it('accepts an adjacent period and attributes exactly one new audit to its actor', function (
    string $start,
    string $end
): void {
    $lastId = AuditLog::query()->max('id');
    $entry = $this->schedule->create([
        ...$this->period,
        'start_time' => $start,
        'end_time' => $end,
    ], $this->actor);
    $audit = AuditLog::query()->where('id', '>', $lastId)->sole();

    expect($entry->fresh()->created_by)->toBe($this->actor->id)
        ->and($audit->event)->toBe('timetable.entry.created')
        ->and($audit->user_id)->toBe($this->actor->id)
        ->and($audit->auditable_type)->toBe($entry->getMorphClass())
        ->and($audit->auditable_id)->toBe($entry->id)
        ->and($audit->properties)->toEqual([
            ...$this->period,
            'start_time' => $start.':00',
            'end_time' => $end.':00',
        ])
        ->and(TimetableEntry::query()->count())->toBe(2);
})->with([
    'ends at existing start' => ['07:15', '08:00'],
    'starts at existing end' => ['08:45', '09:30'],
]);

it('leaves an unchanged timetable entry untouched without attempting a save or audit', function (): void {
    $before = timetableAuditSnapshot();
    $attempted = false;
    $observe = function () use (&$attempted): void {
        $attempted = true;
    };
    TimetableEntry::saving($observe);
    AuditLog::creating($observe);

    $entry = $this->schedule->update($this->original, $this->period, $this->actor);

    expect($entry->is($this->original))->toBeTrue()
        ->and($attempted)->toBeFalse()
        ->and(timetableAuditSnapshot())->toBe($before);
});

it('audits persisted timetable changes and retains the final lesson details after deletion', function (): void {
    $lastId = AuditLog::query()->max('id');
    $entry = $this->schedule->update($this->original, [...$this->period, 'day_of_week' => 3], $this->actor);
    expect($entry->fresh()->day_of_week)->toBe(3);

    $this->schedule->delete($entry, $this->actor);

    $events = AuditLog::query()->where('id', '>', $lastId)->orderBy('id')->get();
    expect($events->pluck('event')->all())->toBe(['timetable.entry.updated', 'timetable.entry.deleted'])
        ->and($events->first()->properties)->toEqual([
            'changed_fields' => ['day_of_week'],
            'changes' => ['day_of_week' => ['old' => 1, 'new' => 3]],
        ])
        ->and($events->last()->properties)->toEqual([
            ...$this->period,
            'day_of_week' => 3,
            'start_time' => '08:00:00',
            'end_time' => '08:45:00',
            'changed_fields' => ['deleted'],
        ]);

    foreach ($events as $audit) {
        expect($audit->user_id)->toBe($this->actor->id)
            ->and($audit->auditable_type)->toBe($this->original->getMorphClass())
            ->and($audit->auditable_id)->toBe($this->original->id);
    }

    $this->assertDatabaseMissing('timetable_entries', ['id' => $this->original->id]);
});

it('preserves academic actor attribution during explicit timetable scheduling', function (string $action, string $state): void {
    $this->actingAs($this->actor, 'web');
    $probe = new AcademicAuditActorProbe($this->actor, $state);
    $probe->watch(TimetableEntry::class, $action);
    $period = [...$this->period, 'day_of_week' => 2];
    $target = $this->original;

    if ($action === 'created') {
        $target = $this->schedule->create($period, $this->actor);
    } elseif ($action === 'updated') {
        $target = $this->schedule->update($target, $period, $this->actor);
    } else {
        $this->schedule->delete($target, $this->actor);
    }

    if ($action === 'deleted') {
        $this->assertModelMissing($target);
    } else {
        expect($target->refresh()->day_of_week)->toBe(2);
    }

    $probe->assertEntries([['timetable.entry.'.$action, $target]]);
})->with(['created', 'updated', 'deleted'])->with(['unchanged', 'replaced', 'cleared']);
