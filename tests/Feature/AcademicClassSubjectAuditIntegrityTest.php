<?php

use App\Models\AcademicClass;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicAuditActorProbe;

beforeEach(function (): void {
    $this->classAuditAdmin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($this->classAuditAdmin);
    AcademicYear::factory()->create([
        'year' => 2027,
        'name' => 'Academic Year 2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
    ]);
    AuditLog::create([
        'event' => 'academic_class.created',
        'user_id' => $this->classAuditAdmin->id,
        'properties' => ['changed_fields' => ['name']],
        'created_at' => now()->subYear(),
    ]);
});

function classSubjectAuditSnapshot(): array
{
    $state = [];

    foreach (['academic_years', 'academic_classes', 'subjects', 'audit_logs'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    $state['links'] = DB::table('academic_class_subject')->orderBy('academic_class_id')->orderBy('subject_id')
        ->get()->map(fn (object $row): array => (array) $row)->all();

    return $state;
}

it('rejects cancelled class and subject writes and rolls back failed audits', function (
    string $entity,
    string $action,
    string $failure
): void {
    $isClass = $entity === 'academic_class';
    $model = $isClass ? AcademicClass::class : Subject::class;
    $routes = $isClass ? 'academic-classes.' : 'subjects.';
    $event = $entity.'.'.$action;
    $payload = [
        'name' => $isClass ? 'Grade Seven A' : 'Mathematics',
        'code' => $isClass ? 'CLS-701' : 'SUB-701',
        'description' => 'Academic record',
        'status' => 'active',
        ...($isClass ? ['grade_level' => 7, 'academic_year' => 2027] : []),
    ];
    $target = $action === 'created' ? null : $model::factory()->create($payload);

    if ($action === 'updated') {
        $payload['name'] = 'Revised '.$payload['name'];
    }

    $before = classSubjectAuditSnapshot();
    $level = DB::transactionLevel();
    $cancelled = false;
    $attempted = false;
    $observed = false;
    $inserted = false;

    if ($failure === 'business') {
        $hook = match ($action) {
            'created' => 'creating',
            'updated' => 'updating',
            'archived' => 'deleting',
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
        $target,
        $payload,
        $failure,
        $level,
        &$attempted,
        &$observed
    ): bool {
        if ($entry->event !== $event) {
            return true;
        }

        $attempted = true;
        $stored = $model::withTrashed()->find($entry->auditable_id);
        $observed = DB::transactionLevel() > $level
            && $stored !== null
            && $stored->name === $payload['name']
            && $stored->trashed() === ($action === 'archived')
            && ($target === null || $target->is($stored))
            && $entry->auditable_type === $stored->getMorphClass()
            && $entry->user_id === $this->classAuditAdmin->id;

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $entry) use ($event, $failure, &$inserted): void {
        if ($entry->event === $event && $failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($entry->id)->exists();

            throw new RuntimeException('Simulated class or subject audit failure.');
        }
    });

    $response = match ($action) {
        'created' => $this->post(route($routes.'store'), $payload),
        'updated' => $this->put(route($routes.'update', $target), $payload),
        'archived' => $this->delete(route($routes.'destroy', $target)),
    };

    expect($cancelled)->toBe($failure === 'business')
        ->and($attempted)->toBe($failure !== 'business')
        ->and($observed)->toBe($failure !== 'business')
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(classSubjectAuditSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['academic_class', 'subject'])
    ->with(['created', 'updated', 'archived'])
    ->with(['business', 'audit cancellation', 'after insert']);

it('requires a persisted class subject change and rolls back the full operation on audit failure', function (
    string $action,
    string $failure
): void {
    $ignored = $failure === 'ignored write';

    if ($ignored && DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The zero-row write simulation uses SQLite temporary triggers.');
    }

    $class = AcademicClass::factory()->create(['academic_year' => 2027]);
    [$existing, $first, $target] = Subject::factory()->count(3)->create(['status' => Subject::STATUS_ACTIVE])->all();
    $assign = $action === 'assigned';
    $class->subjects()->attach($assign ? [$existing->id] : [$existing->id, $target->id]);
    $event = 'academic_class.subject_'.$action;
    $before = classSubjectAuditSnapshot();
    $level = DB::transactionLevel();
    $attempted = false;
    $observed = false;
    $earlierAudit = false;
    $inserted = false;

    AuditLog::creating(function (AuditLog $entry) use (
        $event,
        $class,
        $target,
        $assign,
        $failure,
        $level,
        &$attempted,
        &$observed
    ): bool {
        if ($entry->event !== $event || ($entry->properties['subject_id'] ?? null) !== $target->id) {
            return true;
        }

        $attempted = true;
        $observed = DB::transactionLevel() > $level
            && $class->subjects()->whereKey($target->id)->exists() === $assign
            && $entry->user_id === $this->classAuditAdmin->id
            && $entry->auditable_type === $class->getMorphClass()
            && $entry->auditable_id === $class->id;

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $entry) use (
        $event,
        $first,
        $target,
        $class,
        $failure,
        &$earlierAudit,
        &$inserted
    ): void {
        if ($entry->event !== $event) {
            return;
        }

        if ($entry->properties['subject_id'] === $first->id) {
            $earlierAudit = $class->subjects()->whereKey($first->id)->exists()
                && AuditLog::query()->whereKey($entry->id)->exists();
        }

        if ($entry->properties['subject_id'] === $target->id && $failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($entry->id)->exists();

            throw new RuntimeException('Simulated class subject audit failure.');
        }
    });

    if ($ignored) {
        // Simulate an accepted statement that changes no rows for the target subject.
        $operation = $assign ? 'INSERT' : 'DELETE';
        $row = $assign ? 'NEW' : 'OLD';
        DB::unprepared(sprintf(
            'CREATE TEMP TRIGGER ignore_class_subject_write BEFORE %s ON academic_class_subject
             WHEN %s.academic_class_id = %d AND %s.subject_id = %d BEGIN SELECT RAISE(IGNORE); END',
            $operation, $row, $class->id, $row, $target->id
        ));
    }

    try {
        $response = $assign
            ? $this->post(route('academic-classes.subjects.store', $class), [
                'subject_ids' => [$existing->id, $first->id, $target->id],
            ])
            : $this->delete(route('academic-classes.subjects.destroy', [$class, $target]));
    } finally {
        if ($ignored) {
            DB::unprepared('DROP TRIGGER IF EXISTS temp.ignore_class_subject_write');
        }
    }

    if (! $ignored && $assign) {
        expect($earlierAudit)->toBeTrue();
    }

    expect($attempted)->toBe(! $ignored)
        ->and($observed)->toBe(! $ignored)
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(classSubjectAuditSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['assigned', 'removed'])->with(['ignored write', 'audit cancellation', 'after insert']);

it('audits only newly attached subjects and keeps repeated submissions idempotent', function (): void {
    $class = AcademicClass::factory()->create(['academic_year' => 2027]);
    [$existing, $new] = Subject::factory()->count(2)->create(['status' => Subject::STATUS_ACTIVE])->all();
    $class->subjects()->attach($existing->id);

    for ($attempt = 0; $attempt < 2; $attempt++) {
        $this->post(route('academic-classes.subjects.store', $class), [
            'subject_ids' => [$existing->id, $new->id],
        ])->assertRedirect(route('academic-classes.show', $class))->assertSessionHasNoErrors();
    }

    $entry = AuditLog::query()->where('event', 'academic_class.subject_assigned')->sole();
    expect($class->subjects()->count())->toBe(2)
        ->and($entry->user_id)->toBe($this->classAuditAdmin->id)
        ->and($entry->auditable_type)->toBe($class->getMorphClass())
        ->and($entry->auditable_id)->toBe($class->id)
        ->and($entry->properties)->toBe(['subject_id' => $new->id]);
});

it('rejects removal of a missing assignment without changing unrelated links or history', function (): void {
    $class = AcademicClass::factory()->create(['academic_year' => 2027]);
    [$existing, $missing] = Subject::factory()->count(2)->create(['status' => Subject::STATUS_ACTIVE])->all();
    $class->subjects()->attach($existing->id);
    $before = classSubjectAuditSnapshot();

    $this->delete(route('academic-classes.subjects.destroy', [$class, $missing]))->assertNotFound();

    expect(classSubjectAuditSnapshot())->toBe($before);
});

it('preserves academic actor attribution across class and subject lifecycle writes', function (
    string $entity,
    string $action,
    string $state
): void {
    $isClass = $entity === 'academic_class';
    $model = $isClass ? AcademicClass::class : Subject::class;
    $routes = $isClass ? 'academic-classes.' : 'subjects.';
    $payload = [
        'name' => $isClass ? 'Grade Seven A' : 'Mathematics',
        'code' => $isClass ? 'CLS-701' : 'SUB-701',
        'description' => 'Academic record',
        'status' => 'active',
        ...($isClass ? ['grade_level' => 7, 'academic_year' => 2027] : []),
    ];
    $target = $action === 'created' ? null : $model::factory()->create($payload);

    if ($action === 'updated') {
        $payload['name'] = 'Revised '.$payload['name'];
    }

    $probe = new AcademicAuditActorProbe($this->classAuditAdmin, $state);
    $probe->watch($model, $action === 'archived' ? 'deleted' : $action);
    $payload = [...$payload, ...$probe->input()];
    $response = match ($action) {
        'created' => $this->post(route($routes.'store'), $payload),
        'updated' => $this->put(route($routes.'update', $target), $payload),
        'archived' => $this->delete(route($routes.'destroy', $target), $probe->input()),
    };

    $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
    $target ??= $model::query()->where('code', $payload['code'])->sole();
    expect($target->refresh()->trashed())->toBe($action === 'archived')
        ->and($target->name)->toBe($payload['name']);

    $probe->assertEntries([[$entity.'.'.$action, $target]]);
})->with(['academic_class', 'subject'])
    ->with(['created', 'updated', 'archived'])
    ->with(['unchanged', 'replaced', 'cleared']);

it('preserves academic actor attribution when subject links are inserted or removed', function (
    string $action,
    string $state
): void {
    $class = AcademicClass::factory()->create(['academic_year' => 2027]);
    [$existing, $subject] = Subject::factory()->count(2)->create(['status' => Subject::STATUS_ACTIVE])->all();
    $assign = $action === 'assigned';
    $class->subjects()->attach($assign ? [$existing->id] : [$existing->id, $subject->id]);

    $probe = new AcademicAuditActorProbe($this->classAuditAdmin, $state);
    $probe->watchSubjectLink($assign);
    $response = $assign
        ? $this->post(route('academic-classes.subjects.store', $class), [
            ...$probe->input(),
            'subject_ids' => [$existing->id, $subject->id],
        ])
        : $this->delete(route('academic-classes.subjects.destroy', [$class, $subject]), $probe->input());

    $response->assertRedirect(route('academic-classes.show', $class))->assertSessionHasNoErrors();
    expect($class->subjects()->whereKey($subject->id)->exists())->toBe($assign)
        ->and($class->subjects()->whereKey($existing->id)->exists())->toBeTrue();

    $probe->assertEntries([['academic_class.subject_'.$action, $class]]);
})->with(['assigned', 'removed'])->with(['unchanged', 'replaced', 'cleared']);
