<?php

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AcademicCalendar\AcademicTermService;
use App\Services\AcademicCalendar\AcademicYearService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicAuditActorProbe;

uses(RefreshDatabase::class);

function auditIntegrityYearData(): array
{
    return [
        'year' => 2027,
        'name' => 'Academic Year 2027/2028',
        'start_date' => '2027-09-01',
        'end_date' => '2028-06-30',
    ];
}

function auditIntegrityTermData(): array
{
    return [
        'name' => 'Term 1',
        'term_number' => 1,
        'start_date' => '2027-09-01',
        'end_date' => '2027-12-20',
    ];
}

function auditIntegrityAdmin(): User
{
    return User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);
}

it('does not audit an unchanged academic year update', function (): void {
    $admin = auditIntegrityAdmin();

    $year = AcademicYear::factory()->create(
        auditIntegrityYearData()
    );

    $this->actingAs($admin)
        ->put(
            route('academic-years.update', $year),
            auditIntegrityYearData()
        )
        ->assertRedirect(route('academic-years.show', $year));

    expect(
        AuditLog::query()
            ->where('event', 'academic_year.updated')
            ->where('auditable_id', $year->id)
            ->where('auditable_type', $year->getMorphClass())
            ->count()
    )->toBe(0);
});

it('does not audit an unchanged academic term update', function (): void {
    $admin = auditIntegrityAdmin();

    $year = AcademicYear::factory()->create(
        auditIntegrityYearData()
    );

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        ...auditIntegrityTermData(),
    ]);

    $this->actingAs($admin)
        ->put(
            route('academic-terms.update', $term),
            auditIntegrityTermData()
        )
        ->assertRedirect(route('academic-years.show', $year));

    expect(
        AuditLog::query()
            ->where('event', 'academic_term.updated')
            ->where('auditable_id', $term->id)
            ->where('auditable_type', $term->getMorphClass())
            ->count()
    )->toBe(0);
});

it('rolls back a year update when the audit callback fails', function (): void {
    $year = AcademicYear::factory()->create(
        auditIntegrityYearData()
    );

    $originalName = $year->name;

    expect(fn () => app(AcademicYearService::class)->update(
        $year,
        [
            ...auditIntegrityYearData(),
            'name' => 'Changed Academic Year',
        ],
        function (): void {
            throw new RuntimeException('Simulated audit failure.');
        }
    ))->toThrow(RuntimeException::class);

    expect($year->fresh()->name)->toBe($originalName);
});

it('rolls back a term update when the audit callback fails', function (): void {
    $year = AcademicYear::factory()->create(
        auditIntegrityYearData()
    );

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        ...auditIntegrityTermData(),
    ]);

    expect(fn () => app(AcademicTermService::class)->update(
        $term,
        [
            ...auditIntegrityTermData(),
            'name' => 'Changed Term 1',
        ],
        function (): void {
            throw new RuntimeException('Simulated audit failure.');
        }
    ))->toThrow(RuntimeException::class);

    expect($term->fresh()->name)->toBe('Term 1');
});

it('rolls back term creation when the audit callback fails', function (): void {
    $year = AcademicYear::factory()->create(
        auditIntegrityYearData()
    );

    expect(fn () => app(AcademicTermService::class)->create(
        [
            'academic_year_id' => $year->id,
            ...auditIntegrityTermData(),
        ],
        function (): void {
            throw new RuntimeException('Simulated audit failure.');
        }
    ))->toThrow(RuntimeException::class);

    expect(
        AcademicTerm::query()
            ->where('academic_year_id', $year->id)
            ->count()
    )->toBe(0);
});

it('records only the changed year fields', function (): void {
    $admin = auditIntegrityAdmin();

    $year = AcademicYear::factory()->create(
        auditIntegrityYearData()
    );

    $this->actingAs($admin)
        ->put(
            route('academic-years.update', $year),
            [
                ...auditIntegrityYearData(),
                'name' => 'Revised Academic Year',
            ]
        )
        ->assertRedirect(route('academic-years.show', $year));

    $audit = AuditLog::query()
        ->where('event', 'academic_year.updated')
        ->where('auditable_type', $year->getMorphClass())
        ->where('auditable_id', $year->id)
        ->firstOrFail();

    expect($audit->properties['changed_fields'])->toBe(['name'])
        ->and($audit->user_id)->toBe($admin->id);
});

function calendarWriteSnapshot(): array
{
    $state = [];

    foreach (['academic_years', 'academic_terms', 'audit_logs'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    return $state;
}

it('keeps the calendar and its history consistent when a write or audit fails', function (
    string $entity,
    string $action,
    string $failure
): void {
    $admin = auditIntegrityAdmin();
    $this->actingAs($admin);
    $isTerm = $entity === 'term';
    $creating = $action === 'created';
    $model = $isTerm ? AcademicTerm::class : AcademicYear::class;
    $event = 'academic_'.$entity.'.'.$action;
    $year = $isTerm || ! $creating ? AcademicYear::factory()->create(auditIntegrityYearData()) : null;
    $term = $isTerm && ! $creating
        ? AcademicTerm::factory()->create(['academic_year_id' => $year->id, ...auditIntegrityTermData()])
        : null;
    $payload = $isTerm ? auditIntegrityTermData() : auditIntegrityYearData();

    if (! $creating) {
        $payload['name'] = $isTerm ? 'Revised Term' : 'Revised Academic Year';
    }

    AuditLog::create([
        'event' => $event,
        'user_id' => $admin->id,
        'properties' => ['changed_fields' => ['name']],
        'created_at' => now()->subYear(),
    ]);
    $before = calendarWriteSnapshot();
    $level = DB::transactionLevel();
    $cancelled = false;
    $attempted = false;
    $observed = false;
    $inserted = false;

    if ($failure === 'business') {
        $hook = $creating ? 'creating' : 'updating';
        $model::$hook(function () use (&$cancelled): bool {
            $cancelled = true;

            return false;
        });
    }

    AuditLog::creating(function (AuditLog $entry) use (
        $event,
        $model,
        $admin,
        $payload,
        $year,
        $term,
        $isTerm,
        $creating,
        $failure,
        $level,
        &$attempted,
        &$observed
    ): bool {
        if ($entry->event !== $event) {
            return true;
        }

        $attempted = true;
        $stored = $model::query()->find($entry->auditable_id);
        $observed = DB::transactionLevel() > $level
            && $stored !== null
            && $stored->name === $payload['name']
            && $entry->user_id === $admin->id
            && $entry->auditable_type === $stored->getMorphClass()
            && ($creating || $stored->is($isTerm ? $term : $year))
            && (! $isTerm || ($stored->academic_year_id === $year->id
                && ($entry->properties['academic_year_id'] ?? null) === $year->id));

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $entry) use ($event, $failure, &$inserted): void {
        if ($entry->event === $event && $failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($entry->id)->exists();

            throw new RuntimeException('Simulated calendar audit failure.');
        }
    });

    $response = match ($event) {
        'academic_year.created' => $this->post(route('academic-years.store'), $payload),
        'academic_year.updated' => $this->put(route('academic-years.update', $year), $payload),
        'academic_term.created' => $this->post(route('academic-years.terms.store', $year), $payload),
        'academic_term.updated' => $this->put(route('academic-terms.update', $term), $payload),
    };

    expect($cancelled)->toBe($failure === 'business')
        ->and($attempted)->toBe($failure !== 'business')
        ->and($observed)->toBe($failure !== 'business')
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(calendarWriteSnapshot())->toBe($before);

    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['year', 'term'])
    ->with(['created', 'updated'])
    ->with(['business', 'audit cancellation', 'after insert']);

it('preserves academic actor attribution through calendar callbacks', function (
    string $entity,
    string $action,
    string $state
): void {
    $admin = auditIntegrityAdmin();
    $this->actingAs($admin, 'web');
    $isTerm = $entity === 'term';
    $creating = $action === 'created';
    $model = $isTerm ? AcademicTerm::class : AcademicYear::class;
    $year = $isTerm || ! $creating ? AcademicYear::factory()->create(auditIntegrityYearData()) : null;
    $term = $isTerm && ! $creating
        ? AcademicTerm::factory()->create(['academic_year_id' => $year->id, ...auditIntegrityTermData()])
        : null;
    $payload = $isTerm ? auditIntegrityTermData() : auditIntegrityYearData();

    if (! $creating) {
        $payload['name'] = 'Revised '.$payload['name'];
    }

    $probe = new AcademicAuditActorProbe($admin, $state);
    $probe->watch($model, $action);
    $payload = [...$payload, ...$probe->input()];
    $event = 'academic_'.$entity.'.'.$action;
    $response = match ($event) {
        'academic_year.created' => $this->post(route('academic-years.store'), $payload),
        'academic_year.updated' => $this->put(route('academic-years.update', $year), $payload),
        'academic_term.created' => $this->post(route('academic-years.terms.store', $year), $payload),
        'academic_term.updated' => $this->put(route('academic-terms.update', $term), $payload),
    };

    $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
    $target = $model::query()->where('name', $payload['name'])->sole();

    if ($isTerm) {
        expect($target->academic_year_id)->toBe($year->id);
    }

    $probe->assertEntries([[$event, $target]]);
})->with(['year', 'term'])->with(['created', 'updated'])->with(['unchanged', 'replaced', 'cleared']);
