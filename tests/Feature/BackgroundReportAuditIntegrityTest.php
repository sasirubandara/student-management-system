<?php

use App\Jobs\GenerateReportExport;
use App\Models\AuditLog;
use App\Models\ReportExportRequest;
use App\Models\User;
use App\Services\Reports\ReportExportFileGenerator;
use App\Services\Reports\ReportExportPath;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\AcademicAuditActorProbe;

beforeEach(function (): void {
    config(['app.debug' => false]);
    Storage::fake('local');
    Storage::disk('local')->put('report-exports/unrelated.pdf', 'existing private file');
    $this->owner = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]));
});

function backgroundAuditRequest(User $owner, string $format): ReportExportRequest
{
    $export = ReportExportRequest::create([
        'requested_by' => $owner->id,
        'report_type' => 'attendance',
        'format' => $format,
        'filters' => ['start_date' => '2026-01-01'],
    ]);
    AuditLog::create([
        'user_id' => $owner->id,
        'event' => 'reports.export.requested',
        'auditable_type' => $export->getMorphClass(),
        'auditable_id' => $export->id,
        'properties' => ['report_type' => 'attendance', 'format' => $format],
        'created_at' => now()->subMinute(),
    ]);

    return $export;
}

function backgroundAuditBytes(string $format): string
{
    return ($format === 'pdf' ? '%PDF-1.4' : "PK\x03\x04").' PRIVATE-REPORT-FIXTURE';
}

function backgroundAuditGenerator(string $format): ReportExportFileGenerator
{
    $generator = Mockery::mock(ReportExportFileGenerator::class);
    $generator->shouldReceive('generate')->once()->andReturn(backgroundAuditBytes($format));

    return $generator;
}

function backgroundAuditSnapshot(): array
{
    $state = [];

    foreach (['report_export_requests', 'audit_logs'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    $disk = Storage::disk('local');
    foreach ($disk->allFiles('report-exports') as $path) {
        $state['files'][$path] = $disk->get($path);
    }

    return $state;
}

function backgroundAuditCompleted(User $owner, string $format): ReportExportRequest
{
    $export = backgroundAuditRequest($owner, $format);
    $token = (string) Str::uuid();
    $path = ReportExportPath::file($export->uuid, $token, $format);
    Storage::disk('local')->put($path, backgroundAuditBytes($format));
    $export->update([
        'status' => ReportExportRequest::STATUS_COMPLETED,
        'processing_token' => $token,
        'storage_disk' => 'local',
        'storage_path' => $path,
        'completed_at' => now(),
        'expires_at' => now()->addDay(),
    ]);

    return $export->refresh();
}

it('rejects failed or invalid background output before publishing a file or auditing completion', function (
    string $format,
    string $failure
): void {
    $export = backgroundAuditRequest($this->owner, $format);
    $job = new GenerateReportExport($export->id);
    $before = backgroundAuditSnapshot();
    $generator = Mockery::mock(ReportExportFileGenerator::class);
    $generator->shouldReceive('generate')->once()->andReturnUsing(fn () => match ($failure) {
        'exception' => throw new RuntimeException('PRIVATE-RENDERER-DETAIL'),
        'empty' => '',
        'wrong format' => '<html>PRIVATE-RENDERER-DETAIL</html>',
    });
    $attempted = false;
    AuditLog::creating(function () use (&$attempted): void {
        $attempted = true;
    });

    try {
        $job->handle($generator);
        $this->fail('Invalid report generation unexpectedly succeeded.');
    } catch (RuntimeException $error) {
        $job->failed($error);
    }

    $after = backgroundAuditSnapshot();
    expect($attempted)->toBeFalse()
        ->and($export->refresh()->status)->toBe(ReportExportRequest::STATUS_FAILED)
        ->and($export->failure_message)->toBe('Report generation failed.')
        ->and($export->storage_path)->toBeNull()
        ->and($export->completed_at)->toBeNull()
        ->and($after['audit_logs'])->toBe($before['audit_logs'])
        ->and($after['files'])->toBe($before['files']);
})->with(['pdf', 'xlsx'])->with(['exception', 'empty', 'wrong format']);

it('reverts completed status and removes the attempt file when generation auditing fails', function (
    string $format,
    string $failure
): void {
    $export = backgroundAuditRequest($this->owner, $format);
    $job = new GenerateReportExport($export->id);
    $path = ReportExportPath::file($export->uuid, $job->processingToken, $format);
    $before = backgroundAuditSnapshot();
    $level = DB::transactionLevel();
    $observed = false;
    $inserted = false;

    AuditLog::creating(function (AuditLog $entry) use ($export, $path, $level, $failure, &$observed): bool {
        $stored = $export->fresh();
        $observed = DB::transactionLevel() > $level
            && $stored->status === ReportExportRequest::STATUS_COMPLETED
            && $stored->storage_path === $path
            && Storage::disk('local')->exists($path)
            && $entry->event === 'reports.export.generated'
            && $entry->auditable_id === $export->id
            && $entry->user_id === $this->owner->id;

        return $failure !== 'cancel';
    });
    AuditLog::created(function (AuditLog $entry) use (&$inserted): void {
        $inserted = AuditLog::query()->whereKey($entry->id)->exists();

        throw new RuntimeException('PRIVATE-AUDIT-DETAIL');
    });

    expect(fn () => $job->handle(backgroundAuditGenerator($format)))->toThrow(RuntimeException::class);
    $after = backgroundAuditSnapshot();
    expect($observed)->toBeTrue()
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(DB::transactionLevel())->toBe($level)
        ->and($export->refresh()->status)->toBe(ReportExportRequest::STATUS_PROCESSING)
        ->and($export->storage_path)->toBeNull()
        ->and($export->completed_at)->toBeNull()
        ->and($export->expires_at)->toBeNull()
        ->and($after['audit_logs'])->toBe($before['audit_logs'])
        ->and($after['files'])->toBe($before['files']);
})->with(['pdf', 'xlsx'])->with(['cancel', 'after insert']);

it('keeps the attempt file consistent with an enclosing transaction outcome', function (
    string $format,
    string $outcome
): void {
    $export = backgroundAuditRequest($this->owner, $format);
    $job = new GenerateReportExport($export->id);
    $path = ReportExportPath::file($export->uuid, $job->processingToken, $format);
    $before = backgroundAuditSnapshot();
    $level = DB::transactionLevel();
    DB::beginTransaction();

    try {
        $job->handle(backgroundAuditGenerator($format));
        expect($export->fresh()->status)->toBe(ReportExportRequest::STATUS_COMPLETED)
            ->and(Storage::disk('local')->get($path))->toBe(backgroundAuditBytes($format))
            ->and(AuditLog::query()->where('event', 'reports.export.generated')->count())->toBe(1);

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
        expect(backgroundAuditSnapshot())->toBe($before);

        return;
    }

    $entry = AuditLog::query()->where('event', 'reports.export.generated')->sole();
    expect($entry->user_id)->toBe($this->owner->id)
        ->and($entry->auditable_type)->toBe($export->getMorphClass())
        ->and($entry->auditable_id)->toBe($export->id)
        ->and($entry->properties)->toEqual(['report_type' => 'attendance', 'format' => $format])
        ->and($export->fresh()->storage_path)->toBe($path)
        ->and(Storage::disk('local')->get($path))->toBe(backgroundAuditBytes($format));
})->with(['pdf', 'xlsx'])->with(['commit', 'rollback']);

it('leaves a newer processing attempt intact when ownership changes during rendering', function (string $format): void {
    $export = backgroundAuditRequest($this->owner, $format);
    $job = new GenerateReportExport($export->id);
    $next = (string) Str::uuid();
    $path = ReportExportPath::file($export->uuid, $next, $format);
    $expected = null;
    $generator = Mockery::mock(ReportExportFileGenerator::class);
    $generator->shouldReceive('generate')->once()->andReturnUsing(function () use ($export, $next, $path, $format, &$expected): string {
        $export->fresh()->update(['processing_token' => $next]);
        Storage::disk('local')->put($path, 'new attempt');
        $expected = backgroundAuditSnapshot();

        return backgroundAuditBytes($format);
    });

    $job->handle($generator);
    $job->failed(new RuntimeException('Stale worker failure.'));

    expect(backgroundAuditSnapshot())->toBe($expected);
})->with(['pdf', 'xlsx']);

it('withholds the private download and restores history on audit failure', function (
    string $format,
    string $failure
): void {
    $export = backgroundAuditCompleted($this->owner, $format);
    $before = backgroundAuditSnapshot();
    $attempted = false;
    $inserted = false;

    AuditLog::creating(function (AuditLog $entry) use ($export, $failure, &$attempted): bool {
        $attempted = $entry->event === 'reports.export.downloaded'
            && $entry->user_id === $this->owner->id
            && $entry->auditable_id === $export->id;

        return $failure !== 'cancel';
    });
    AuditLog::created(function (AuditLog $entry) use (&$inserted): void {
        $inserted = AuditLog::query()->whereKey($entry->id)->exists();

        throw new RuntimeException('PRIVATE-AUDIT-DETAIL');
    });

    $response = $this->actingAs($this->owner)->get(route('reports.exports.download', $export->uuid));

    $response->assertStatus(500)->assertHeaderMissing('Content-Disposition');
    expect($attempted)->toBeTrue()
        ->and($inserted)->toBe($failure === 'after insert')
        ->and($response->baseResponse)->not->toBeInstanceOf(StreamedResponse::class)
        ->and($response->getContent())->not->toContain('PRIVATE-AUDIT-DETAIL')
        ->not->toContain('PRIVATE-REPORT-FIXTURE')
        ->and(backgroundAuditSnapshot())->toBe($before);
})->with(['pdf', 'xlsx'])->with(['cancel', 'after insert']);

it('refuses empty or wrong-format private files without logging download initiation', function (
    string $format,
    string $damage
): void {
    $export = backgroundAuditCompleted($this->owner, $format);
    Storage::disk('local')->put($export->storage_path, $damage === 'empty' ? '' : '<html>PRIVATE-REPORT-FIXTURE</html>');
    $before = backgroundAuditSnapshot();

    $response = $this->actingAs($this->owner)->get(route('reports.exports.download', $export->uuid));

    $response->assertNotFound()->assertHeaderMissing('Content-Disposition');
    expect($response->getContent())->not->toContain('PRIVATE-REPORT-FIXTURE')
        ->and(backgroundAuditSnapshot())->toBe($before);
})->with(['pdf', 'xlsx'])->with(['empty', 'wrong format']);

it('preserves private files and audit history when a report download is rejected', function (
    string $reason,
    int $status
): void {
    $export = backgroundAuditCompleted($this->owner, 'pdf');
    $actor = $this->owner;
    switch ($reason) {
        case 'other owner':
            $actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
            break;
        case 'expired':
            $export->update(['expires_at' => now()->subMinute()]);
            break;
        case 'processing':
            $export->update(['status' => ReportExportRequest::STATUS_PROCESSING]);
            break;
        case 'unexpected path':
            $export->update(['storage_path' => 'report-exports/unrelated.pdf']);
            break;
        case 'unexpected disk':
            $export->update(['storage_disk' => 'public']);
            break;
        case 'missing':
            Storage::disk('local')->delete($export->storage_path);
            break;
    }
    $before = backgroundAuditSnapshot();

    $response = $this->actingAs($actor)->get(route('reports.exports.download', $export->uuid));
    $response->assertStatus($status)->assertHeaderMissing('Content-Disposition');
    expect($response->getContent())->not->toContain('PRIVATE-REPORT-FIXTURE')
        ->not->toContain($export->processing_token)
        ->and(backgroundAuditSnapshot())->toBe($before);
})->with([
    ['other owner', 404],
    ['expired', 410],
    ['processing', 409],
    ['unexpected path', 404],
    ['unexpected disk', 404],
    ['missing', 404],
]);

it('streams only the owned private file with a single minimal download audit', function (string $format): void {
    $export = backgroundAuditCompleted($this->owner, $format);
    $before = backgroundAuditSnapshot();
    $response = $this->actingAs($this->owner)->get(route('reports.exports.download', $export->uuid));

    $response->assertOk()->assertDownload('academic-attendance-report.'.$format)
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $entry = AuditLog::query()->where('event', 'reports.export.downloaded')->sole();
    expect($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->streamedContent())->toBe(backgroundAuditBytes($format))
        ->and($entry->user_id)->toBe($this->owner->id)
        ->and($entry->auditable_id)->toBe($export->id)
        ->and($entry->auditable_type)->toBe($export->getMorphClass())
        ->and($entry->properties)->toEqual(['report_type' => 'attendance', 'format' => $format])
        ->and(AuditLog::query()->count())->toBe(count($before['audit_logs']) + 1)
        ->and(backgroundAuditSnapshot()['files'])->toBe($before['files']);
})->with(['pdf', 'xlsx']);

it('attributes a download to the authorized downloader despite an ambient guard change', function (string $state): void {
    $export = backgroundAuditCompleted($this->owner, 'pdf');
    $this->actingAs($this->owner);
    $probe = new AcademicAuditActorProbe($this->owner, $state);
    Event::listen(TransactionBeginning::class, static function () use ($probe): void {
        $probe->changeGuard();
    });

    $this->get(route('reports.exports.download', $export->uuid))->assertOk();
    $probe->assertEntries([['reports.export.downloaded', $export]]);
})->with(['replaced', 'cleared']);
