<?php

use App\Models\ReportExportRequest;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function makeCleanupTestExport(
    array $attributes = []
): ReportExportRequest {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    return ReportExportRequest::create(array_merge([
        'requested_by' => $user->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'processing_token' => (string) Str::uuid(),
    ], $attributes));
}

function cleanupTestPath(ReportExportRequest $export): string
{
    return 'report-exports/'
        .$export->uuid
        .'/'
        .$export->processing_token
        .'/report.'
        .$export->format;
}

it('does not modify export requests during a dry run', function (): void {
    Storage::fake('local');

    $export = makeCleanupTestExport([
        'status' => ReportExportRequest::STATUS_PROCESSING,
        'started_at' => now()->subHour(),
    ]);

    $path = cleanupTestPath($export);

    Storage::disk('local')->put($path, 'incomplete');

    $this->artisan('reports:cleanup-exports')
        ->assertExitCode(0);

    expect($export->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_PROCESSING);

    Storage::disk('local')->assertExists($path);
});

it('recovers stale processing requests and deletes incomplete files', function (): void {
    Storage::fake('local');

    $export = makeCleanupTestExport([
        'status' => ReportExportRequest::STATUS_PROCESSING,
        'started_at' => now()->subHour(),
    ]);

    $path = cleanupTestPath($export);

    Storage::disk('local')->put($path, 'incomplete');

    $this->artisan('reports:cleanup-exports', [
        '--execute' => true,
    ])->assertExitCode(0);

    expect($export->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_FAILED)
        ->and($export->fresh()->failure_message)
        ->toBe('Report generation failed.');

    Storage::disk('local')->assertMissing($path);
});

it('does not interrupt recently started processing requests', function (): void {
    Storage::fake('local');

    $export = makeCleanupTestExport([
        'status' => ReportExportRequest::STATUS_PROCESSING,
        'started_at' => now()->subMinutes(5),
    ]);

    $path = cleanupTestPath($export);

    Storage::disk('local')->put($path, 'in-progress');

    $this->artisan('reports:cleanup-exports', [
        '--execute' => true,
    ])->assertExitCode(0);

    expect($export->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_PROCESSING);

    Storage::disk('local')->assertExists($path);
});

it('expires completed reports and removes their private files', function (): void {
    Storage::fake('local');

    $export = makeCleanupTestExport([
        'status' => ReportExportRequest::STATUS_COMPLETED,
        'started_at' => now()->subDays(3),
        'completed_at' => now()->subDays(2),
        'expires_at' => now()->subDay(),
    ]);

    $path = cleanupTestPath($export);

    Storage::disk('local')->put($path, '%PDF-1.4 existing');

    $export->update([
        'storage_disk' => 'local',
        'storage_path' => $path,
    ]);

    $this->artisan('reports:cleanup-exports', [
        '--execute' => true,
    ])->assertExitCode(0);

    $stored = $export->fresh();

    expect($stored->status)
        ->toBe(ReportExportRequest::STATUS_EXPIRED)
        ->and($stored->storage_path)->toBeNull()
        ->and($stored->storage_disk)->toBeNull();

    Storage::disk('local')->assertMissing($path);
});

it('preserves completed reports that have not expired', function (): void {
    Storage::fake('local');

    $export = makeCleanupTestExport([
        'status' => ReportExportRequest::STATUS_COMPLETED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(30),
        'expires_at' => now()->addDay(),
    ]);

    $path = cleanupTestPath($export);

    Storage::disk('local')->put($path, '%PDF-1.4 valid');

    $export->update([
        'storage_disk' => 'local',
        'storage_path' => $path,
    ]);

    $this->artisan('reports:cleanup-exports', [
        '--execute' => true,
    ])->assertExitCode(0);

    expect($export->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_COMPLETED)
        ->and($export->fresh()->storage_path)->toBe($path);

    Storage::disk('local')->assertExists($path);
});

it('retries cleanup of previously expired requests', function (): void {
    Storage::fake('local');

    $export = makeCleanupTestExport([
        'status' => ReportExportRequest::STATUS_EXPIRED,
        'expires_at' => now()->subDay(),
    ]);

    $path = cleanupTestPath($export);

    Storage::disk('local')->put($path, 'leftover');

    $this->artisan('reports:cleanup-exports', [
        '--execute' => true,
    ])->assertExitCode(0);

    Storage::disk('local')->assertMissing($path);
});
