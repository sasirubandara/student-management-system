<?php

use App\Models\AcademicClass;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentPromotion;
use App\Models\User;
use App\Services\StudentPromotions\StudentPromotionService;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Support\AcademicAuditActorProbe;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($this->admin);
    $this->student = Student::factory()->create(['status' => Student::STATUS_ACTIVE]);
    $this->sourceClass = AcademicClass::factory()->create([
        'grade_level' => 9,
        'academic_year' => 2026,
        'status' => AcademicClass::STATUS_ACTIVE,
    ]);
    $this->payload = [
        'student_id' => $this->student->id,
        'academic_class_id' => $this->sourceClass->id,
        'enrollment_date' => '2026-01-15',
        'status' => StudentEnrollment::STATUS_ACTIVE,
        'notes' => 'Original enrollment notes',
    ];
    AuditLog::create([
        'event' => 'enrollment.created',
        'user_id' => $this->admin->id,
        'properties' => ['changed_fields' => ['status']],
        'created_at' => now()->subYear(),
    ]);
});

function enrollmentPromotionSnapshot(): array
{
    $state = [];

    foreach (['student_enrollments', 'student_promotions', 'audit_logs', 'notifications'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    return $state;
}

it('stops cancelled enrollment writes and rolls back failed enrollment audits', function (
    string $action,
    string $failure
): void {
    $creating = $action === 'created';
    $target = $creating ? null : StudentEnrollment::factory()->create($this->payload);
    $payload = $creating ? $this->payload : [
        'enrollment_date' => '2026-02-10',
        'status' => StudentEnrollment::STATUS_WITHDRAWN,
        'notes' => 'Revised enrollment notes',
    ];
    $before = enrollmentPromotionSnapshot();
    $level = DB::transactionLevel();
    $event = 'enrollment.'.$action;
    $cancelled = false;
    $attempted = false;
    $observed = false;
    $inserted = false;

    if ($failure === 'business') {
        $hook = $creating ? 'creating' : 'updating';
        StudentEnrollment::$hook(function () use (&$cancelled): bool {
            $cancelled = true;

            return false;
        });
    }

    AuditLog::creating(function (AuditLog $entry) use (
        $event,
        $target,
        $payload,
        $level,
        $failure,
        &$attempted,
        &$observed
    ): bool {
        $attempted = true;
        $stored = StudentEnrollment::query()->find($entry->auditable_id);
        $observed = DB::transactionLevel() > $level
            && $entry->event === $event
            && $entry->user_id === $this->admin->id
            && $stored !== null
            && $entry->auditable_type === $stored->getMorphClass()
            && ($target === null || $target->is($stored))
            && $stored->student_id === $this->student->id
            && $stored->academic_class_id === $this->sourceClass->id
            && $stored->status === $payload['status']
            && $stored->enrollment_date->toDateString() === $payload['enrollment_date']
            && $stored->notes === $payload['notes'];

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $entry) use ($failure, &$inserted): void {
        if ($failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($entry->id)->exists();

            throw new RuntimeException('Simulated enrollment audit failure.');
        }
    });

    $response = $creating
        ? $this->post(route('student-enrollments.store'), $payload)
        : $this->put(route('student-enrollments.update', $target), $payload);

    expect($cancelled)->toBe($failure === 'business')
        ->and($attempted)->toBe($failure !== 'business')
        ->and($observed)->toBe($failure !== 'business')
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(enrollmentPromotionSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['created', 'updated'])
    ->with(['business', 'audit cancellation', 'after insert']);

function progressionAuditDestination(string $type): AcademicClass
{
    AcademicYear::factory()->create([
        'year' => 2027,
        'name' => 'Academic Year 2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
    ]);

    return AcademicClass::factory()->create([
        'grade_level' => $type === StudentPromotion::TYPE_ADVANCED ? 10 : 9,
        'academic_year' => 2027,
        'status' => AcademicClass::STATUS_ACTIVE,
    ]);
}

it('stops at the first failed promotion write and restores the entire transaction', function (
    string $type,
    string $failure
): void {
    $source = StudentEnrollment::factory()->create($this->payload);
    $destination = progressionAuditDestination($type);
    $actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $before = enrollmentPromotionSnapshot();
    $level = DB::transactionLevel();
    $steps = [];
    $observed = false;
    $inserted = false;

    StudentEnrollment::updating(function (StudentEnrollment $row) use ($failure, $source, &$steps): bool {
        if ($source->is($row) && $row->status === StudentEnrollment::STATUS_COMPLETED) {
            $steps[] = 'source';
        }

        return $failure !== 'source';
    });

    StudentEnrollment::creating(function () use ($failure, &$steps): bool {
        $steps[] = 'destination';

        return $failure !== 'destination';
    });

    StudentPromotion::creating(function () use ($failure, &$steps): bool {
        $steps[] = 'promotion';

        return $failure !== 'promotion';
    });

    AuditLog::creating(function (AuditLog $entry) use (
        $failure,
        $source,
        $destination,
        $actor,
        $type,
        $level,
        &$steps,
        &$observed
    ): bool {
        $steps[] = 'audit';
        $link = StudentPromotion::query()->find($entry->auditable_id);
        $next = StudentEnrollment::query()->find($link?->destination_enrollment_id);
        $observed = DB::transactionLevel() > $level
            && $entry->event === 'student.promotion.created'
            && $entry->user_id === $actor->id
            && $link !== null
            && $entry->auditable_type === $link->getMorphClass()
            && $link->promoted_by === $actor->id
            && $link->promotion_type === $type
            && $link->student_id === $source->student_id
            && $link->source_enrollment_id === $source->id
            && $source->fresh()->status === StudentEnrollment::STATUS_COMPLETED
            && $next !== null
            && $next->student_id === $source->student_id
            && $next->academic_class_id === $destination->id
            && $next->status === StudentEnrollment::STATUS_ACTIVE;

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $entry) use ($failure, &$inserted): void {
        if ($failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($entry->id)->exists();

            throw new RuntimeException('Simulated promotion audit failure.');
        }
    });

    $error = null;

    try {
        app(StudentPromotionService::class)->promote(
            $source, $destination, $type, '2027-02-10', 'Private promotion notes', $actor
        );
    } catch (RuntimeException $exception) {
        $error = $exception;
    }

    $expected = match ($failure) {
        'source' => ['source'],
        'destination' => ['source', 'destination'],
        'promotion' => ['source', 'destination', 'promotion'],
        default => ['source', 'destination', 'promotion', 'audit'],
    };

    expect($steps)->toBe($expected)
        ->and($error)->toBeInstanceOf(RuntimeException::class)
        ->and($error)->not->toBeInstanceOf(PDOException::class)
        ->and($observed)->toBe(in_array('audit', $expected, true))
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(enrollmentPromotionSnapshot())->toBe($before);
})->with([StudentPromotion::TYPE_ADVANCED, StudentPromotion::TYPE_REPEATED])
    ->with(['source', 'destination', 'promotion', 'audit cancellation', 'after insert']);

it('preserves committed promotion history and its single audit on replay', function (string $type): void {
    $source = StudentEnrollment::factory()->create($this->payload);
    $destination = progressionAuditDestination($type);
    $actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $promote = fn () => app(StudentPromotionService::class)->promote(
        $source, $destination, $type, '2027-02-10', 'Private promotion notes', $actor
    );

    $promotion = $promote();
    $entry = AuditLog::query()->where('event', 'student.promotion.created')->sole();
    $before = enrollmentPromotionSnapshot();

    expect($entry->user_id)->toBe($actor->id)
        ->and($entry->auditable_type)->toBe($promotion->getMorphClass())
        ->and($entry->auditable_id)->toBe($promotion->id)
        ->and($entry->properties)->not->toHaveKey('notes')
        ->and($source->fresh()->status)->toBe(StudentEnrollment::STATUS_COMPLETED)
        ->and($promote)->toThrow(ValidationException::class)
        ->and(enrollmentPromotionSnapshot())->toBe($before);
})->with([StudentPromotion::TYPE_ADVANCED, StudentPromotion::TYPE_REPEATED]);

it('rolls back enrollment and audit together when database notification delivery fails after insertion', function (): void {
    $recipient = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $before = enrollmentPromotionSnapshot();
    $level = DB::transactionLevel();
    $observed = false;

    Event::listen(NotificationSent::class, function (NotificationSent $event) use ($recipient, $level, &$observed): void {
        // Other eligible users may receive the notification before the selected recipient.
        if (
            $event->channel !== 'database'
            || ($event->notification->event ?? null) !== 'enrollment.created'
            || ! ($event->notifiable instanceof User)
            || ! $event->notifiable->is($recipient)
        ) {
            return;
        }

        $enrollment = StudentEnrollment::query()->where('student_id', $this->student->id)->sole();
        $observed = DB::transactionLevel() > $level
            && $recipient->notifications()
                ->whereKey($event->notification->id)
                ->where('type', 'enrollment.created')->exists()
            && AuditLog::query()->where('event', 'enrollment.created')
                ->where('auditable_type', $enrollment->getMorphClass())
                ->where('auditable_id', $enrollment->id)
                ->where('user_id', $this->admin->id)->exists();

        throw new RuntimeException('Simulated enrollment notification failure.');
    });

    $response = $this->post(route('student-enrollments.store'), $this->payload);

    expect($observed)->toBeTrue()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(enrollmentPromotionSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
});

it('leaves enrollment history untouched on an unchanged update', function (): void {
    $source = StudentEnrollment::factory()->create($this->payload);
    $before = enrollmentPromotionSnapshot();

    $this->put(route('student-enrollments.update', $source), $this->payload)
        ->assertRedirect(route('student-enrollments.show', $source))
        ->assertSessionHasNoErrors();

    expect(enrollmentPromotionSnapshot())->toBe($before);
});

it('preserves academic actor attribution during enrollment writes', function (string $action, string $state): void {
    $target = $action === 'created' ? null : StudentEnrollment::factory()->create($this->payload);
    $probe = new AcademicAuditActorProbe($this->admin, $state);
    $probe->watch(StudentEnrollment::class, $action);

    $response = $action === 'created'
        ? $this->post(route('student-enrollments.store'), [...$this->payload, ...$probe->input()])
        : $this->put(route('student-enrollments.update', $target), [
            ...$probe->input(),
            'enrollment_date' => '2026-02-10',
            'status' => StudentEnrollment::STATUS_WITHDRAWN,
            'notes' => 'Revised enrollment notes',
        ]);

    $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
    $target ??= StudentEnrollment::query()->where('student_id', $this->student->id)->sole();
    expect($target->refresh()->status)->toBe($action === 'updated'
        ? StudentEnrollment::STATUS_WITHDRAWN : StudentEnrollment::STATUS_ACTIVE);

    $probe->assertEntries([['enrollment.'.$action, $target]]);
})->with(['created', 'updated'])->with(['unchanged', 'replaced', 'cleared']);

it('preserves academic actor attribution during explicit student promotion', function (string $type, string $state): void {
    $source = StudentEnrollment::factory()->create($this->payload);
    $destination = progressionAuditDestination($type);
    $probe = new AcademicAuditActorProbe($this->admin, $state);
    $probe->watch(StudentEnrollment::class, 'updated');

    $promotion = app(StudentPromotionService::class)->promote(
        $source, $destination, $type, '2027-02-10', 'Private promotion notes', $this->admin
    );

    expect($promotion->promoted_by)->toBe($this->admin->id)
        ->and($source->fresh()->status)->toBe(StudentEnrollment::STATUS_COMPLETED)
        ->and(StudentEnrollment::query()->findOrFail($promotion->destination_enrollment_id)->academic_class_id)->toBe($destination->id);

    $probe->assertEntries([['student.promotion.created', $promotion]]);
})->with([StudentPromotion::TYPE_ADVANCED, StudentPromotion::TYPE_REPEATED])
    ->with(['unchanged', 'replaced', 'cleared']);
