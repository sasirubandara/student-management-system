<?php

use App\Jobs\GenerateReportExport;
use App\Models\AuditLog;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\Reports\ReportExportRequestCreator;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AcademicAuditActorProbe;

beforeEach(function (): void {
    // Use the test database so a queue fake cannot hide early dispatch.
    config([
        'queue.default' => 'audit_test',
        'queue.connections.audit_test' => [
            'driver' => 'database',
            'connection' => DB::getDefaultConnection(),
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ],
    ]);

    $this->actor = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($this->actor);
    $this->student = Student::factory()->create();
    $existing = ReportExportRequest::create([
        'requested_by' => $this->actor->id,
        'report_type' => 'attendance',
        'format' => 'pdf',
        'filters' => [],
    ]);
    AuditLog::create([
        'user_id' => $this->actor->id,
        'event' => 'reports.export.requested',
        'auditable_type' => $existing->getMorphClass(),
        'auditable_id' => $existing->id,
        'properties' => ['report_type' => 'attendance', 'format' => 'pdf'],
        'created_at' => now()->subDay(),
    ]);
});

function queuedReportAuditInput(string $type, string $format, Student $student): array
{
    return [
        'report_type' => $type,
        'format' => $format,
        ...($type === 'student'
            ? ['student_id' => $student->id]
            : ['filters' => ['start_date' => '2026-01-01', 'end_date' => '2026-12-31']]),
    ];
}

function queuedReportAuditSnapshot(): array
{
    $state = [];

    foreach (['report_export_requests', 'audit_logs', 'jobs'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    return $state;
}

it('refuses to return an unpersisted export request from the creator', function (string $format): void {
    $before = queuedReportAuditSnapshot();
    $cancelled = false;
    ReportExportRequest::creating(function () use (&$cancelled): bool {
        $cancelled = true;

        return false;
    });

    $input = queuedReportAuditInput('student', $format, $this->student);
    expect(fn () => app(ReportExportRequestCreator::class)->create($this->actor, $input))
        ->toThrow(RuntimeException::class);
    expect($cancelled)->toBeTrue()
        ->and(queuedReportAuditSnapshot())->toBe($before);
})->with(['pdf', 'xlsx']);

it('stops a cancelled export request before auditing or queueing', function (string $type, string $format): void {
    $before = queuedReportAuditSnapshot();
    $level = DB::transactionLevel();
    $cancelled = false;
    $audited = false;

    ReportExportRequest::creating(function () use (&$cancelled): bool {
        $cancelled = true;

        return false;
    });
    AuditLog::creating(function () use (&$audited): void {
        $audited = true;
    });

    $response = $this->postJson(route('reports.exports.store'), queuedReportAuditInput($type, $format, $this->student));

    expect($cancelled)->toBeTrue()
        ->and($audited)->toBeFalse()
        ->and(DB::transactionLevel())->toBe($level)
        ->and(queuedReportAuditSnapshot())->toBe($before);
    $response->assertStatus(500)->assertJsonMissingPath('data.uuid')->assertSessionMissing('success');
})->with(['student', 'attendance', 'examination'])
    ->with(['pdf', 'xlsx']);

it('rolls back the pending export request when its audit fails', function (string $type, string $failure): void {
    $before = queuedReportAuditSnapshot();
    $level = DB::transactionLevel();
    $observed = false;
    $inserted = false;

    AuditLog::creating(function (AuditLog $audit) use ($type, $failure, $level, &$observed): bool {
        $stored = ReportExportRequest::query()->find($audit->auditable_id);
        $observed = DB::transactionLevel() > $level
            && $stored !== null
            && $stored->status === ReportExportRequest::STATUS_PENDING
            && $stored->requested_by === $this->actor->id
            && $stored->report_type === $type
            && $audit->event === 'reports.export.requested'
            && $audit->auditable_type === $stored->getMorphClass()
            && $audit->user_id === $this->actor->id
            && DB::table('jobs')->doesntExist();

        return $failure !== 'cancel';
    });
    AuditLog::created(function (AuditLog $audit) use (&$inserted): void {
        $inserted = AuditLog::query()->whereKey($audit->id)->exists();

        throw new RuntimeException('Simulated report request audit failure.');
    });

    $response = $this->post(route('reports.exports.store'), queuedReportAuditInput($type, 'xlsx', $this->student));

    expect($observed)->toBeTrue()
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(queuedReportAuditSnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['student', 'attendance', 'examination'])
    ->with(['cancel', 'after insert']);

it('queues exactly one report job only after the enclosing application transaction commits', function (
    string $type,
    string $format,
    string $outcome
): void {
    $input = queuedReportAuditInput($type, $format, $this->student);
    $before = queuedReportAuditSnapshot();
    $level = DB::transactionLevel();
    $queued = [];
    Event::listen(JobQueued::class, function (JobQueued $event) use (&$queued): void {
        if ($event->job instanceof GenerateReportExport) {
            $queued[] = [$event->job->exportRequestId, DB::transactionLevel()];
        }
    });

    // RefreshDatabase owns the surrounding test transaction. Only close our own level.
    DB::beginTransaction();

    try {
        $response = $this->postJson(route('reports.exports.store'), $input);
        $response->assertCreated()->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.filters')->assertJsonMissingPath('data.processing_token')
            ->assertJsonMissingPath('data.storage_path');

        $export = ReportExportRequest::query()->where('uuid', $response->json('data.uuid'))->sole();
        $audit = AuditLog::query()->where('event', 'reports.export.requested')
            ->where('auditable_type', $export->getMorphClass())->where('auditable_id', $export->id)->sole();

        expect($export->requested_by)->toBe($this->actor->id)
            ->and($export->status)->toBe(ReportExportRequest::STATUS_PENDING)
            ->and($export->report_type)->toBe($type)
            ->and($export->format)->toBe($format)
            ->and($export->filters)->toEqual($input['filters'] ?? ['student_id' => $this->student->id])
            ->and($audit->user_id)->toBe($this->actor->id)
            ->and($audit->properties)->toEqual(['report_type' => $type, 'format' => $format])
            ->and(DB::transactionLevel())->toBe($level + 1)
            ->and($queued)->toBe([])
            ->and(DB::table('jobs')->count())->toBe(0);

        if ($outcome === 'commit') {
            DB::commit();
        } else {
            DB::rollBack();
        }
    } finally {
        if (DB::transactionLevel() > $level) {
            DB::rollBack($level);
        }
    }

    expect(DB::transactionLevel())->toBe($level);

    if ($outcome === 'rollback') {
        // A later unrelated commit must not release a discarded callback.
        DB::transaction(fn () => DB::table('jobs')->count());
        expect($queued)->toBe([])
            ->and(queuedReportAuditSnapshot())->toBe($before);

        return;
    }

    $job = DB::table('jobs')->sole();
    expect($queued)->toBe([[$export->id, $level]])
        ->and($job->queue)->toBe('report-exports')
        ->and($job->attempts)->toBe(0)
        ->and($job->reserved_at)->toBeNull()
        ->and(ReportExportRequest::query()->count())->toBe(count($before['report_export_requests']) + 1)
        ->and(AuditLog::query()->count())->toBe(count($before['audit_logs']) + 1);
})->with(['student', 'attendance', 'examination'])
    ->with(['pdf', 'xlsx'])
    ->with(['commit', 'rollback']);

it('rejects invalid or unauthorized export requests before persistence', function (string $scenario): void {
    $input = queuedReportAuditInput('student', 'pdf', $this->student);

    if ($scenario === 'archived') {
        $this->student->delete();
    } elseif ($scenario === 'format') {
        $input['format'] = 'unsupported';
    } else {
        $input['filters'] = ['start_date' => '2026-01-01'];
    }

    $before = queuedReportAuditSnapshot();
    $attempted = false;
    $observe = function () use (&$attempted): void {
        $attempted = true;
    };
    ReportExportRequest::creating($observe);
    AuditLog::creating($observe);

    $response = $this->postJson(route('reports.exports.store'), $input);

    if ($scenario === 'archived') {
        $response->assertForbidden();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors([$scenario]);
    }

    expect($attempted)->toBeFalse()
        ->and(queuedReportAuditSnapshot())->toBe($before);
})->with(['archived', 'format', 'filters']);

it('attributes a queued export to the same requester even if the guard changes during persistence', function (string $state): void {
    $probe = new AcademicAuditActorProbe($this->actor, $state);
    $probe->watch(ReportExportRequest::class, 'created');

    $response = $this->postJson(route('reports.exports.store'), queuedReportAuditInput('student', 'pdf', $this->student));
    $response->assertCreated();

    $export = ReportExportRequest::query()->where('uuid', $response->json('data.uuid'))->sole();
    expect($export->requested_by)->toBe($this->actor->id);
    $probe->assertEntries([['reports.export.requested', $export]]);
})->with(['replaced', 'cleared']);
