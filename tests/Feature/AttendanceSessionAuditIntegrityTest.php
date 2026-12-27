<?php

use App\Models\AcademicClass;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AcademicAuditActorProbe;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->staff = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->assignment = TeachingAssignment::factory()->create([
        'teacher_id' => Teacher::factory()->create(['status' => Teacher::STATUS_ACTIVE])->id,
        'academic_class_id' => AcademicClass::factory()->create(['status' => AcademicClass::STATUS_ACTIVE])->id,
        'subject_id' => Subject::factory()->create(['status' => Subject::STATUS_ACTIVE])->id,
    ]);
    $this->payload = [
        'teaching_assignment_id' => $this->assignment->id,
        'attendance_date' => today()->subDay()->toDateString(),
    ];
    $this->history = AttendanceSession::create([
        ...$this->payload,
        'attendance_date' => today()->subDays(2)->toDateString(),
        'created_by' => $this->staff->id,
    ]);
    $enrollment = StudentEnrollment::factory()->create([
        'student_id' => Student::factory()->create(['status' => Student::STATUS_ACTIVE])->id,
        'academic_class_id' => $this->assignment->academic_class_id,
        'status' => StudentEnrollment::STATUS_ACTIVE,
    ]);
    $this->history->studentAttendances()->create([
        'student_enrollment_id' => $enrollment->id,
        'status' => StudentAttendance::STATUS_PRESENT,
        'remarks' => 'Private historical remark',
    ]);
    AuditLog::create([
        'event' => 'attendance.session_created',
        'user_id' => $this->staff->id,
        'auditable_type' => $this->history->getMorphClass(),
        'auditable_id' => $this->history->id,
        'properties' => ['changed_fields' => ['teaching_assignment_id', 'attendance_date', 'created_by']],
        'created_at' => now()->subDays(2),
    ]);
});

function attendanceSessionAuditSnapshot(): array
{
    $state = [];

    foreach (['attendance_sessions', 'student_attendances', 'teaching_assignments', 'audit_logs', 'notifications'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    return $state;
}

it('stops cancelled session writes and restores attendance history on audit failure', function (
    string $operation,
    string $failure
): void {
    $deleting = $operation === 'delete';
    $actor = $operation === 'staff create' ? $this->staff : $this->admin;
    $this->actingAs($actor);
    $target = $deleting ? AttendanceSession::create([...$this->payload, 'created_by' => $this->staff->id]) : null;
    $event = $deleting ? 'attendance.session_deleted' : 'attendance.session_created';
    $before = attendanceSessionAuditSnapshot();
    $level = DB::transactionLevel();
    $cancelled = false;
    $attempted = false;
    $observed = false;
    $inserted = false;

    if ($failure === 'business') {
        $hook = $deleting ? 'deleting' : 'creating';
        AttendanceSession::$hook(function () use (&$cancelled): bool {
            $cancelled = true;

            return false;
        });
    }

    AuditLog::creating(function (AuditLog $entry) use (
        $target,
        $event,
        $actor,
        $level,
        $failure,
        &$attempted,
        &$observed
    ): bool {
        $attempted = true;
        $stored = AttendanceSession::query()->find($entry->auditable_id);
        $observed = DB::transactionLevel() > $level
            && $entry->event === $event
            && $entry->user_id === $actor->id
            && $entry->auditable_type === $this->history->getMorphClass()
            && $entry->auditable_id !== null
            && ($target !== null
                ? $entry->auditable_id === $target->id && $stored === null
                : $stored?->created_by === $actor->id
                    && $stored->teaching_assignment_id === $this->assignment->id
                    && $stored->attendance_date->toDateString() === $this->payload['attendance_date']);

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $entry) use ($failure, &$inserted): void {
        if ($failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($entry->id)->exists();

            throw new RuntimeException('Simulated attendance session audit failure.');
        }
    });

    $response = $deleting
        ? $this->delete(route('attendance-sessions.destroy', $target))
        : $this->post(route('attendance-sessions.store'), $this->payload);

    expect($cancelled)->toBe($failure === 'business')
        ->and($attempted)->toBe($failure !== 'business')
        ->and($observed)->toBe($failure !== 'business')
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(attendanceSessionAuditSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['admin create', 'staff create', 'delete'])
    ->with(['business', 'audit cancellation', 'after insert']);

it('rolls back the new session, audit and delivered database notification together', function (string $role): void {
    $actor = $this->{$role};
    $recipient = $role === 'admin' ? $this->staff : $this->admin;
    $before = attendanceSessionAuditSnapshot();
    $level = DB::transactionLevel();
    $observed = false;

    Event::listen(NotificationSent::class, function (NotificationSent $event) use (
        $actor,
        $recipient,
        $level,
        &$observed
    ): void {
        // Other eligible users may receive the notification before the selected recipient.
        if (
            $event->channel !== 'database'
            || ($event->notification->event ?? null) !== 'attendance.session_created'
            || ! ($event->notifiable instanceof User)
            || ! $event->notifiable->is($recipient)
        ) {
            return;
        }

        $session = AttendanceSession::query()->whereDate('attendance_date', $this->payload['attendance_date'])->sole();
        $observed = DB::transactionLevel() > $level
            && $recipient->notifications()
                ->whereKey($event->notification->id)
                ->where('type', 'attendance.session_created')->exists()
            && AuditLog::query()->where('event', 'attendance.session_created')
                ->where('user_id', $actor->id)
                ->where('auditable_type', $session->getMorphClass())
                ->where('auditable_id', $session->id)->exists();

        throw new RuntimeException('Simulated attendance notification failure.');
    });

    $response = $this->actingAs($actor)->post(route('attendance-sessions.store'), $this->payload);

    expect($observed)->toBeTrue()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(attendanceSessionAuditSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['admin', 'staff']);

it('attributes session creation and subsequent empty session deletion to their respective actors', function (
    string $role
): void {
    $actor = $this->{$role};
    $recipient = $role === 'admin' ? $this->staff : $this->admin;
    $lastId = AuditLog::query()->max('id');
    $response = $this->actingAs($actor)->post(route('attendance-sessions.store'), $this->payload);
    $session = AttendanceSession::query()->whereDate('attendance_date', $this->payload['attendance_date'])->sole();

    $response->assertRedirect(route('attendance-sessions.show', $session))->assertSessionHasNoErrors();
    expect($session->created_by)->toBe($actor->id)
        ->and($recipient->notifications()->where('type', 'attendance.session_created')->count())->toBe(1)
        ->and($actor->notifications()->exists())->toBeFalse();

    $this->actingAs($this->admin)->delete(route('attendance-sessions.destroy', $session))
        ->assertRedirect(route('attendance-sessions.index'))->assertSessionHasNoErrors();

    $entries = AuditLog::query()->where('id', '>', $lastId)->orderBy('id')->get();
    expect($entries->pluck('event')->all())->toBe(['attendance.session_created', 'attendance.session_deleted'])
        ->and($entries->pluck('user_id')->all())->toBe([$actor->id, $this->admin->id])
        ->and($entries->first()->properties)->toBe([
            'changed_fields' => ['teaching_assignment_id', 'attendance_date', 'created_by'],
        ])
        ->and($entries->last()->properties)->toBe(['changed_fields' => ['deleted']]);

    foreach ($entries as $entry) {
        expect($entry->auditable_type)->toBe($session->getMorphClass())
            ->and($entry->auditable_id)->toBe($session->id);
    }

    $this->assertDatabaseMissing('attendance_sessions', ['id' => $session->id]);
    expect($this->history->studentAttendances()->count())->toBe(1);
})->with(['admin', 'staff']);

it('preserves attendance history and suppresses side effects on rejected session operations', function (
    string $scenario
): void {
    $payload = $this->payload;
    $this->actingAs($scenario === 'staff deletion' ? $this->staff : $this->admin);
    $target = $this->history;

    switch ($scenario) {
        case 'duplicate':
            $payload['attendance_date'] = $this->history->attendance_date->toDateString();
            break;
        case 'future':
            $payload['attendance_date'] = today()->addDay()->toDateString();
            break;
        case 'teacher':
            $this->assignment->teacher->update(['status' => Teacher::STATUS_INACTIVE]);
            break;
        case 'class':
            $this->assignment->academicClass->update(['status' => AcademicClass::STATUS_INACTIVE]);
            break;
        case 'subject':
            $this->assignment->subject->update(['status' => Subject::STATUS_INACTIVE]);
            break;
        case 'staff deletion':
            $target = AttendanceSession::create([...$payload, 'created_by' => $this->staff->id]);
            break;
    }

    $before = attendanceSessionAuditSnapshot();
    $attempted = false;
    $observe = function () use (&$attempted): void {
        $attempted = true;
    };
    AttendanceSession::creating($observe);
    AttendanceSession::deleting($observe);
    AuditLog::creating($observe);

    if ($scenario === 'staff deletion') {
        $this->delete(route('attendance-sessions.destroy', $target))->assertForbidden();
    } elseif ($scenario === 'recorded attendance') {
        $this->delete(route('attendance-sessions.destroy', $target))
            ->assertRedirect(route('attendance-sessions.show', $target))
            ->assertSessionHasErrors('attendance_session');
    } else {
        $this->post(route('attendance-sessions.store'), $payload)
            ->assertSessionHasErrors($scenario === 'future' ? 'attendance_date' : 'teaching_assignment_id');
    }

    expect($attempted)->toBeFalse()
        ->and(attendanceSessionAuditSnapshot())->toBe($before);
})->with(['duplicate', 'future', 'teacher', 'class', 'subject', 'staff deletion', 'recorded attendance']);

it('checks assignment availability and duplicates inside the session creation transaction', function (
    string $change
): void {
    $this->actingAs($this->admin);
    $before = attendanceSessionAuditSnapshot();
    $level = DB::transactionLevel();
    $injected = false;
    $attempted = false;

    // Simulate a state change at transaction entry on the same connection.
    Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (
        $change,
        $level,
        &$injected
    ): void {
        if ($injected || $event->connection->transactionLevel() !== $level + 1) {
            return;
        }

        $injected = true;

        if ($change === 'duplicate') {
            AttendanceSession::withoutEvents(fn () => AttendanceSession::create([
                ...$this->payload,
                'created_by' => $this->staff->id,
            ]));
        } else {
            DB::table('teachers')->where('id', $this->assignment->teacher_id)
                ->update(['status' => Teacher::STATUS_INACTIVE]);
        }
    });

    $observe = function () use (&$attempted): void {
        $attempted = true;
    };
    AttendanceSession::creating($observe);
    AuditLog::creating($observe);

    $response = $this->post(route('attendance-sessions.store'), $this->payload);

    expect($injected)->toBeTrue()
        ->and($attempted)->toBeFalse()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(attendanceSessionAuditSnapshot())->toBe($before);
    $response->assertSessionHasErrors('teaching_assignment_id')->assertSessionMissing('success');
})->with(['duplicate', 'inactive teacher']);

it('preserves academic actor attribution across attendance session writes', function (
    string $operation,
    string $state
): void {
    $deleting = $operation === 'delete';
    $actor = $operation === 'staff create' ? $this->staff : $this->admin;
    $this->actingAs($actor, 'web');
    $target = $deleting ? AttendanceSession::create([...$this->payload, 'created_by' => $this->staff->id]) : null;

    $probe = new AcademicAuditActorProbe($actor, $state);
    $probe->watch(AttendanceSession::class, $deleting ? 'deleted' : 'created');
    $response = $deleting
        ? $this->delete(route('attendance-sessions.destroy', $target), $probe->input())
        : $this->post(route('attendance-sessions.store'), [...$this->payload, ...$probe->input()]);

    $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

    if ($deleting) {
        $this->assertModelMissing($target);
    } else {
        $target = AttendanceSession::query()->whereDate('attendance_date', $this->payload['attendance_date'])->sole();
        expect($target->created_by)->toBe($actor->id)
            ->and($actor->notifications()->where('type', 'attendance.session_created')->exists())->toBeFalse();
    }

    expect($this->history->studentAttendances()->count())->toBe(1);
    $probe->assertEntries([[$deleting ? 'attendance.session_deleted' : 'attendance.session_created', $target]]);
})->with(['admin create', 'staff create', 'delete'])->with(['unchanged', 'replaced', 'cleared']);
