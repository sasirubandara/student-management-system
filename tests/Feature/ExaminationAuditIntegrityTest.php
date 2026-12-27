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
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AcademicAuditActorProbe;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($this->admin);
    $year = AcademicYear::factory()->create([
        'year' => 2027,
        'name' => 'Examination Audit 2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
    ]);
    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'term_number' => 1,
        'start_date' => '2027-01-01',
        'end_date' => '2027-03-31',
    ]);
    $this->assignment = examAuditAssignment();
    $this->payload = [
        'teaching_assignment_id' => $this->assignment->id,
        'academic_term_id' => $term->id,
        'title' => 'Assessment One',
        'exam_type' => Examination::TYPE_MIDTERM,
        'exam_date' => '2027-02-10',
        'start_time' => '09:00',
        'end_time' => '10:00',
        'maximum_marks' => '100.00',
        'pass_marks' => '40.00',
    ];
    AuditLog::create([
        'event' => 'examination.created',
        'user_id' => $this->admin->id,
        'properties' => ['changed_fields' => ['title']],
        'created_at' => now()->subYear(),
    ]);
});

function examAuditAssignment(?int $teacher = null, ?int $class = null): TeachingAssignment
{
    return TeachingAssignment::factory()->create([
        'teacher_id' => $teacher ?? Teacher::factory()->create(['status' => Teacher::STATUS_ACTIVE])->id,
        'academic_class_id' => $class ?? AcademicClass::factory()->create([
            'academic_year' => 2027,
            'status' => AcademicClass::STATUS_ACTIVE,
        ])->id,
        'subject_id' => Subject::factory()->create(['status' => Subject::STATUS_ACTIVE])->id,
    ]);
}

function examAuditRecord(array $data, User $admin, bool $withResults = false): Examination
{
    $exam = Examination::create([
        ...$data,
        'created_by' => $admin->id,
        'start_time' => isset($data['start_time']) ? $data['start_time'].':00' : null,
        'end_time' => isset($data['end_time']) ? $data['end_time'].':00' : null,
    ]);

    if ($withResults) {
        foreach ([80 => 'B', 65 => 'C', 50 => 'D'] as $marks => $grade) {
            $enrollment = StudentEnrollment::factory()->create([
                'student_id' => Student::factory()->create(['status' => Student::STATUS_ACTIVE])->id,
                'academic_class_id' => $exam->teachingAssignment->academic_class_id,
                'enrollment_date' => '2027-01-10',
                'status' => StudentEnrollment::STATUS_ACTIVE,
            ]);
            $exam->results()->create([
                'student_enrollment_id' => $enrollment->id,
                'marks_obtained' => $marks,
                'grade' => $grade,
                'remarks' => 'Private assessment feedback',
            ]);
        }
    }

    return $exam;
}

function examAuditSnapshot(): array
{
    $state = [];

    foreach (['examinations', 'examination_results', 'student_enrollments', 'audit_logs', 'notifications'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    return $state;
}

function examAuditGrades(Examination $exam): array
{
    return $exam->results()->orderByDesc('marks_obtained')->pluck('grade')->all();
}

it('stops cancelled examination writes and restores scheduled examinations and grades on audit failure', function (
    string $action,
    string $failure
): void {
    $target = $action === 'created' ? null : examAuditRecord($this->payload, $this->admin, $action === 'updated');
    $before = examAuditSnapshot();
    $level = DB::transactionLevel();
    $cancelled = false;
    $attempted = false;
    $observed = false;
    $inserted = false;
    $gradeWrites = 0;

    if ($failure === 'business') {
        $hook = match ($action) {
            'created' => 'creating',
            'updated' => 'updating',
            'deleted' => 'deleting',
        };
        Examination::$hook(function () use (&$cancelled): bool {
            $cancelled = true;

            return false;
        });
    }

    ExaminationResult::updating(function () use (&$gradeWrites): void {
        $gradeWrites++;
    });

    AuditLog::creating(function (AuditLog $audit) use (
        $action,
        $failure,
        $target,
        $level,
        &$attempted,
        &$observed
    ): bool {
        $attempted = true;
        $stored = Examination::query()->find($audit->auditable_id);
        $observed = DB::transactionLevel() > $level
            && $audit->event === 'examination.'.$action
            && $audit->user_id === $this->admin->id
            && $audit->auditable_type === (new Examination)->getMorphClass()
            && $audit->auditable_id !== null
            && ($target === null || $audit->auditable_id === $target->id)
            && match ($action) {
                'created' => $stored?->start_time === '09:00:00' && $stored->created_by === $this->admin->id,
                'updated' => $stored?->maximum_marks === '90.00'
                    && $stored->start_time === '08:30:00'
                    && examAuditGrades($stored) === ['A', 'B', 'C']
                    && ($audit->properties['grades_recalculated'] ?? null) === 3,
                'deleted' => $stored === null,
            };

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $audit) use ($failure, &$inserted): void {
        if ($failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($audit->id)->exists();

            throw new RuntimeException('Simulated examination audit failure.');
        }
    });

    $response = match ($action) {
        'created' => $this->post(route('examinations.store'), $this->payload),
        'updated' => $this->put(route('examinations.update', $target), [
            ...$this->payload,
            'maximum_marks' => '90.00',
            'start_time' => '08:30',
        ]),
        'deleted' => $this->delete(route('examinations.destroy', $target)),
    };

    expect($cancelled)->toBe($failure === 'business')
        ->and($attempted)->toBe($failure !== 'business')
        ->and($gradeWrites)->toBe($action === 'updated' && $failure !== 'business' ? 3 : 0)
        ->and($observed)->toBe($failure !== 'business')
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(examAuditSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['created', 'updated', 'deleted'])
    ->with(['business', 'audit cancellation', 'after insert']);

it('aborts at a cancelled grade write and restores earlier grades and the examination', function (int $position): void {
    $exam = examAuditRecord($this->payload, $this->admin, true);
    $before = examAuditSnapshot();
    $level = DB::transactionLevel();
    $attempts = 0;
    $persisted = [];
    $observed = false;
    $audited = false;

    ExaminationResult::updated(function (ExaminationResult $result) use (&$persisted): void {
        if ($result->fresh()->grade === $result->grade && $result->wasChanged('grade')) {
            $persisted[] = $result->id;
        }
    });

    ExaminationResult::updating(function () use ($exam, $position, $level, &$attempts, &$observed): bool {
        if (++$attempts === $position) {
            $observed = DB::transactionLevel() > $level && $exam->fresh()->maximum_marks === '90.00';

            return false;
        }

        return true;
    });

    AuditLog::creating(function () use (&$audited): void {
        $audited = true;
    });

    $response = $this->put(route('examinations.update', $exam), [
        ...$this->payload,
        'maximum_marks' => '90.00',
        'start_time' => '08:30',
    ]);

    expect($observed)->toBeTrue()
        ->and($attempts)->toBe($position)
        ->and(array_unique($persisted))->toHaveCount($position - 1)
        ->and($audited)->toBeFalse()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(examAuditSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with([1, 2, 3]);

it('recalculates all grades with a single attributable audit and preserves marks and remarks', function (
    bool $scheduled
): void {
    $data = $this->payload;
    if (! $scheduled) {
        unset($data['academic_term_id'], $data['start_time'], $data['end_time']);
    }

    $exam = examAuditRecord($data, $this->admin, true);
    $lastId = AuditLog::query()->max('id');
    $original = $exam->results()->orderBy('id')->get(['id', 'student_enrollment_id', 'marks_obtained', 'remarks'])->toArray();

    $this->put(route('examinations.update', $exam), [...$data, 'maximum_marks' => '90.00'])
        ->assertRedirect(route('examinations.show', $exam))
        ->assertSessionHasNoErrors();

    $audit = AuditLog::query()->where('id', '>', $lastId)->sole();
    expect($exam->fresh()->maximum_marks)->toBe('90.00')
        ->and(examAuditGrades($exam))->toBe(['A', 'B', 'C'])
        ->and($exam->results()->orderBy('id')->get(['id', 'student_enrollment_id', 'marks_obtained', 'remarks'])->toArray())
        ->toBe($original)
        ->and($audit->event)->toBe('examination.updated')
        ->and($audit->user_id)->toBe($this->admin->id)
        ->and($audit->auditable_type)->toBe($exam->getMorphClass())
        ->and($audit->auditable_id)->toBe($exam->id)
        ->and($audit->properties)->toEqual([
            'changed_fields' => ['maximum_marks'],
            'changes' => ['maximum_marks' => ['old' => '100.00', 'new' => '90.00']],
            'grades_recalculated' => 3,
        ]);
})->with(['scheduled' => [true], 'historical' => [false]]);

it('rejects overlapping examinations before any examination, grade or audit write', function (
    string $resource,
    string $operation
): void {
    $other = $resource === 'teacher'
        ? examAuditAssignment(teacher: $this->assignment->teacher_id)
        : examAuditAssignment(class: $this->assignment->academic_class_id);
    examAuditRecord([...$this->payload, 'teaching_assignment_id' => $other->id], $this->admin);
    $target = $operation === 'update'
        ? examAuditRecord([...$this->payload, 'exam_date' => '2027-02-11'], $this->admin, true)
        : null;
    $data = [
        ...$this->payload,
        'title' => 'Assessment Two',
        'start_time' => '09:59',
        'end_time' => '11:00',
        'maximum_marks' => '90.00',
    ];
    $before = examAuditSnapshot();
    $attempted = false;
    $observe = function () use (&$attempted): void {
        $attempted = true;
    };
    Examination::saving($observe);
    ExaminationResult::saving($observe);
    AuditLog::creating($observe);

    $response = $target === null
        ? $this->post(route('examinations.store'), $data)
        : $this->put(route('examinations.update', $target), $data);

    $response->assertSessionHasErrors('start_time')->assertSessionMissing('success');
    expect($attempted)->toBeFalse()
        ->and(examAuditSnapshot())->toBe($before);
})->with(['teacher', 'class'])
    ->with(['create', 'update']);

it('restores the examination and audit history after database notification delivery fails', function (): void {
    $recipient = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $before = examAuditSnapshot();
    $level = DB::transactionLevel();
    $observed = false;

    Event::listen(NotificationSent::class, function (NotificationSent $event) use ($recipient, $level, &$observed): void {
        // Other eligible users may receive the notification before the selected recipient.
        if (
            $event->channel !== 'database'
            || ($event->notification->event ?? null) !== 'examination.created'
            || ! ($event->notifiable instanceof User)
            || ! $event->notifiable->is($recipient)
        ) {
            return;
        }

        $exam = Examination::query()->sole();
        $observed = DB::transactionLevel() > $level
            && $recipient->notifications()
                ->whereKey($event->notification->id)
                ->where('type', 'examination.created')->exists()
            && AuditLog::query()->where('event', 'examination.created')
                ->where('auditable_type', $exam->getMorphClass())
                ->where('auditable_id', $exam->id)
                ->where('user_id', $this->admin->id)->exists();

        throw new RuntimeException('Simulated examination notification failure.');
    });

    $response = $this->post(route('examinations.store'), $this->payload);

    expect($observed)->toBeTrue()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(examAuditSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
});

it('preserves examination results and audit history for rejected or unchanged operations', function (
    string $operation
): void {
    $exam = examAuditRecord($this->payload, $this->admin, true);
    $before = examAuditSnapshot();
    $attempted = false;
    $observe = function () use (&$attempted): void {
        $attempted = true;
    };
    Examination::saving($observe);
    Examination::deleting($observe);
    ExaminationResult::saving($observe);
    AuditLog::creating($observe);

    if ($operation === 'delete') {
        $this->delete(route('examinations.destroy', $exam))
            ->assertRedirect(route('examinations.show', $exam))
            ->assertSessionHas('error')->assertSessionMissing('success');
    } elseif ($operation === 'below recorded marks') {
        $this->put(route('examinations.update', $exam), [...$this->payload, 'maximum_marks' => '79.00'])
            ->assertSessionHasErrors('maximum_marks')->assertSessionMissing('success');
    } else {
        $this->put(route('examinations.update', $exam), $this->payload)
            ->assertRedirect(route('examinations.show', $exam))
            ->assertSessionHasNoErrors();
    }

    expect($attempted)->toBeFalse()
        ->and(examAuditSnapshot())->toBe($before);
})->with(['delete', 'below recorded marks', 'unchanged']);

it('preserves academic actor attribution across examination writes and grade recalculation', function (
    string $action,
    string $state
): void {
    $target = $action === 'created' ? null : examAuditRecord($this->payload, $this->admin, $action === 'updated');
    $probe = new AcademicAuditActorProbe($this->admin, $state);
    $probe->watch(Examination::class, $action);
    $response = match ($action) {
        'created' => $this->post(route('examinations.store'), [...$this->payload, ...$probe->input()]),
        'updated' => $this->put(route('examinations.update', $target), [
            ...$this->payload,
            ...$probe->input(),
            'maximum_marks' => '90.00',
            'start_time' => '08:30',
        ]),
        'deleted' => $this->delete(route('examinations.destroy', $target), $probe->input()),
    };

    $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
    $target ??= Examination::query()->sole();

    if ($action === 'deleted') {
        $this->assertModelMissing($target);
    } else {
        expect($target->refresh()->created_by)->toBe($this->admin->id);

        if ($action === 'updated') {
            expect($target->maximum_marks)->toBe('90.00')
                ->and(examAuditGrades($target))->toBe(['A', 'B', 'C']);
        }
    }

    $probe->assertEntries([['examination.'.$action, $target]]);
})->with(['created', 'updated', 'deleted'])->with(['unchanged', 'replaced', 'cleared']);
