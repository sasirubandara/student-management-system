<?php

use App\Jobs\GenerateReportExport;
use App\Models\AuditLog;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Reports\ReportExportFileGenerator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;

function makeQueuedReportExport(
    User $user,
    array $attributes = []
): ReportExportRequest {
    return ReportExportRequest::create(array_merge([
        'requested_by' => $user->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
    ], $attributes));
}

it('generates an authorized report and stores it privately', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff);

    $generator = Mockery::mock(ReportExportFileGenerator::class);

    $generator->shouldReceive('generate')
        ->once()
        ->andReturn('%PDF-1.4 test content');

    $job = new GenerateReportExport($export->id);

    $job->handle($generator);

    $stored = $export->fresh();

    expect($stored->status)
        ->toBe(ReportExportRequest::STATUS_COMPLETED)
        ->and($stored->storage_disk)->toBe('local')
        ->and($stored->storage_path)->toBe(
            'report-exports/'
                .$export->uuid
                .'/'
                .$job->processingToken
                .'/report.pdf'
        )
        ->and($stored->started_at)->not->toBeNull()
        ->and($stored->completed_at)->not->toBeNull()
        ->and($stored->expires_at)->not->toBeNull();

    Storage::disk('local')->assertExists($stored->storage_path);

    expect(Storage::disk('local')->get($stored->storage_path))
        ->toBe('%PDF-1.4 test content');

    Storage::disk('public')->assertMissing($stored->storage_path);

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'reports.export.generated',
        'user_id' => $staff->id,
        'auditable_id' => $export->id,
    ]);

    $generationAuditCount = AuditLog::query()
        ->where('event', 'reports.export.generated')
        ->where('user_id', $staff->id)
        ->where('auditable_id', $export->id)
        ->count();

    expect($generationAuditCount)->toBe(1);
});

it('does not regenerate an already completed report', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff, [
        'status' => ReportExportRequest::STATUS_COMPLETED,
        'storage_disk' => 'local',
        'storage_path' => 'report-exports/existing/report.pdf',
        'completed_at' => now(),
        'expires_at' => now()->addDay(),
    ]);

    $generator = Mockery::mock(ReportExportFileGenerator::class);

    $generator->shouldNotReceive('generate');

    (new GenerateReportExport($export->id))->handle($generator);

    expect($export->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_COMPLETED);
});

it('rejects processing when the requester becomes inactive', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff);

    $staff->update(['is_active' => false]);

    $generator = Mockery::mock(ReportExportFileGenerator::class);

    $generator->shouldNotReceive('generate');

    $job = new GenerateReportExport($export->id);

    expect(fn () => $job->handle($generator))
        ->toThrow(RuntimeException::class);

    Storage::disk('local')->assertMissing(
        'report-exports/'
            .$export->uuid
            .'/'
            .$job->processingToken
            .'/report.pdf'
    );
});

it('rechecks archived student permissions before generation', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();

    $export = makeQueuedReportExport($staff, [
        'report_type' => ReportExportRequest::REPORT_STUDENT,
        'filters' => ['student_id' => $student->id],
    ]);

    // The student is archived after the export is requested.
    $student->delete();

    $generator = Mockery::mock(ReportExportFileGenerator::class);

    $generator->shouldNotReceive('generate');

    $job = new GenerateReportExport($export->id);

    expect(fn () => $job->handle($generator))
        ->toThrow(AuthorizationException::class);

    Storage::disk('local')->assertMissing(
        'report-exports/'
            .$export->uuid
            .'/'
            .$job->processingToken
            .'/report.pdf'
    );
});

it('records a safe failure status after the queue reports failure', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff);

    $generator = Mockery::mock(ReportExportFileGenerator::class);

    $generator->shouldReceive('generate')
        ->once()
        ->andThrow(new RuntimeException(
            'Sensitive internal generator details'
        ));

    $job = new GenerateReportExport($export->id);

    expect(fn () => $job->handle($generator))
        ->toThrow(RuntimeException::class);

    // Simulate Laravel invoking the job's terminal failure callback.
    $job->failed(new RuntimeException('Generation failed'));

    $stored = $export->fresh();

    expect($stored->status)
        ->toBe(ReportExportRequest::STATUS_FAILED)
        ->and($stored->failure_message)
        ->toBe('Report generation failed.')
        ->and($stored->storage_path)->toBeNull()
        ->and($stored->storage_disk)->toBeNull();

    expect($stored->failure_message)
        ->not->toContain('Sensitive internal generator details');

    Storage::disk('local')->assertMissing(
        'report-exports/'
            .$export->uuid
            .'/'
            .$job->processingToken
            .'/report.pdf'
    );
});

it('removes an incomplete private file after terminal failure', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff, [
        'status' => ReportExportRequest::STATUS_PROCESSING,
        'started_at' => now()->subMinute(),
    ]);

    $job = new GenerateReportExport($export->id);

    $export->update([
        'processing_token' => $job->processingToken,
    ]);

    $path = 'report-exports/'
        .$export->uuid
        .'/'
        .$job->processingToken
        .'/report.pdf';

    Storage::disk('local')->put(
        $path,
        '%PDF-1.4 incomplete report'
    );

    Storage::disk('local')->assertExists($path);

    $job->failed(new RuntimeException('Generation interrupted'));

    $stored = $export->fresh();

    expect($stored->status)
        ->toBe(ReportExportRequest::STATUS_FAILED)
        ->and($stored->storage_path)->toBeNull()
        ->and($stored->failure_message)
        ->toBe('Report generation failed.');

    Storage::disk('local')->assertMissing($path);
});

it('preserves completed exports when a stale failure callback runs', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $job = new GenerateReportExport(0);
    $processingToken = $job->processingToken;

    $export = makeQueuedReportExport($staff, [
        'status' => ReportExportRequest::STATUS_COMPLETED,
        'processing_token' => $processingToken,
        'started_at' => now()->subMinutes(2),
        'completed_at' => now(),
        'expires_at' => now()->addDay(),
    ]);

    $path = 'report-exports/'
        .$export->uuid
        .'/'
        .$processingToken
        .'/report.pdf';

    Storage::disk('local')->put(
        $path,
        '%PDF-1.4 completed report'
    );

    $export->update([
        'storage_disk' => 'local',
        'storage_path' => $path,
    ]);

    (new GenerateReportExport($export->id))
        ->failed(new RuntimeException('Late failure callback'));

    $stored = $export->fresh();

    expect($stored->status)
        ->toBe(ReportExportRequest::STATUS_COMPLETED)
        ->and($stored->storage_path)->toBe($path);

    Storage::disk('local')->assertExists($path);
});

it('does not process a report that is already being generated', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff, [
        'status' => ReportExportRequest::STATUS_PROCESSING,
        'started_at' => now(),
    ]);

    $generator = Mockery::mock(ReportExportFileGenerator::class);

    $generator->shouldNotReceive('generate');

    (new GenerateReportExport($export->id))
        ->handle($generator);

    expect($export->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_PROCESSING);
});

it('rolls back completion when generation audit logging fails', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff);

    $generator = Mockery::mock(ReportExportFileGenerator::class);

    $generator->shouldReceive('generate')
        ->once()
        ->andReturn('%PDF-1.4 generated report');

    $auditLogger = Mockery::mock(
        AuditLogger::class
    );

    $auditLogger->shouldReceive('record')
        ->once()
        ->andThrow(new RuntimeException(
            'Simulated audit database failure'
        ));

    app()->instance(
        AuditLogger::class,
        $auditLogger
    );

    $job = new GenerateReportExport($export->id);

    expect(fn () => $job->handle($generator))
        ->toThrow(
            RuntimeException::class,
            'Simulated audit database failure'
        );

    // Direct invocation does not automatically call failed().
    $job->failed(
        new RuntimeException('Simulated audit database failure')
    );

    $stored = $export->fresh();

    expect($stored->status)
        ->toBe(ReportExportRequest::STATUS_FAILED)
        ->and($stored->storage_disk)->toBeNull()
        ->and($stored->storage_path)->toBeNull()
        ->and($stored->completed_at)->toBeNull();

    Storage::disk('local')->assertMissing(
        'report-exports/'
            .$export->uuid
            .'/'
            .$job->processingToken
            .'/report.pdf'
    );

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'reports.export.generated',
        'auditable_id' => $export->id,
    ]);
});

it('does not record a second generation audit when the job runs again', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff);

    $generator = Mockery::mock(ReportExportFileGenerator::class);

    $generator->shouldReceive('generate')
        ->once()
        ->andReturn('%PDF-1.4 generated report');

    $job = new GenerateReportExport($export->id);

    $job->handle($generator);

    expect($export->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_COMPLETED);

    // A duplicate delivery must not regenerate the completed file.
    $job->handle($generator);

    $auditCount = AuditLog::query()
        ->where('event', 'reports.export.generated')
        ->where('auditable_id', $export->id)
        ->count();

    expect($auditCount)->toBe(1);
});

it('does not let an old job fail a newer processing attempt', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff);

    $oldJob = new GenerateReportExport($export->id);
    $newJob = new GenerateReportExport($export->id);

    expect($oldJob->processingToken)
        ->not->toBe($newJob->processingToken);

    // Simulate a newer job that now owns processing.
    $export->update([
        'status' => ReportExportRequest::STATUS_PROCESSING,
        'processing_token' => $newJob->processingToken,
        'started_at' => now(),
    ]);

    // The older job reports failure after losing ownership.
    $oldJob->failed(
        new RuntimeException('Old worker failed')
    );

    $stored = $export->fresh();

    expect($stored->status)
        ->toBe(ReportExportRequest::STATUS_PROCESSING)
        ->and($stored->processing_token)
        ->toBe($newJob->processingToken)
        ->and($stored->failure_message)->toBeNull();
});

it('does not let an old job delete a newer attempt file', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff);

    $oldJob = new GenerateReportExport($export->id);
    $newJob = new GenerateReportExport($export->id);

    $newPath = 'report-exports/'
        .$export->uuid
        .'/'
        .$newJob->processingToken
        .'/report.pdf';

    $export->update([
        'status' => ReportExportRequest::STATUS_PROCESSING,
        'processing_token' => $newJob->processingToken,
        'started_at' => now(),
    ]);

    Storage::disk('local')->put(
        $newPath,
        'Current attempt file'
    );

    // A late failure callback from the previous attempt.
    $oldJob->failed(new RuntimeException('Old attempt failed'));

    expect($export->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_PROCESSING)
        ->and($export->fresh()->processing_token)
        ->toBe($newJob->processingToken);

    Storage::disk('local')->assertExists($newPath);

    expect(Storage::disk('local')->get($newPath))
        ->toBe('Current attempt file');
});

it('limits terminal failure updates to the owning export request', function (): void {
    Storage::fake('local');

    $requester = User::factory()->create();

    $first = ReportExportRequest::create([
        'requested_by' => $requester->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PROCESSING,
        'started_at' => now(),
    ]);

    $job = new GenerateReportExport($first->id);

    // Deliberately reproduce a matching-token situation.
    // Even then, the callback must affect only its own row.
    $first->update([
        'processing_token' => $job->processingToken,
    ]);

    $second = ReportExportRequest::create([
        'requested_by' => $requester->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PROCESSING,
        'processing_token' => $job->processingToken,
        'started_at' => now(),
    ]);

    $job->failed(new RuntimeException('Test failure'));

    expect($first->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_FAILED)
        ->and($second->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_PROCESSING);
});

it('rejects invalid persisted export identifiers before generating report content', function (): void {
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = makeQueuedReportExport($staff);

    $export->forceFill([
        'uuid' => 'invalid-export-identifier',
    ])->save();

    $generator = Mockery::mock(
        ReportExportFileGenerator::class
    );

    $generator->shouldNotReceive('generate');

    $job = new GenerateReportExport($export->id);

    expect(fn () => $job->handle($generator))
        ->toThrow(InvalidArgumentException::class);

    $job->failed(
        new RuntimeException('Report generation failed.')
    );

    $stored = $export->fresh();

    expect($stored->status)
        ->toBe(ReportExportRequest::STATUS_FAILED)
        ->and($stored->storage_disk)->toBeNull()
        ->and($stored->storage_path)->toBeNull()
        ->and($stored->failure_message)
        ->toBe('Report generation failed.');

    expect(Storage::disk('local')->allFiles())
        ->toBe([]);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'reports.export.generated',
        'auditable_id' => $export->id,
    ]);
});
