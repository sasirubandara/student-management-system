<?php

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;
use App\Models\User;
use App\Services\Reports\ReportExportFileGenerator;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

it('completes an attendance export from HTTP request to download', function (
    string $format,
    string $signature
): void {
    Queue::fake();
    Storage::fake('local');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    // Step 1: Create an export through the real HTTP endpoint.
    $creation = $this->actingAs($staff)->postJson(
        route('reports.exports.store'),
        [
            'report_type' => 'attendance',
            'format' => $format,
            'filters' => [],
        ]
    );

    $creation->assertCreated()
        ->assertJsonPath('data.status', 'pending');

    $uuid = $creation->json('data.uuid');

    $export = ReportExportRequest::query()
        ->where('uuid', $uuid)
        ->firstOrFail();

    expect($export->requested_by)->toBe($staff->id);

    // Step 2: Inspect the queued job without running a worker.
    $queuedJob = null;

    Queue::assertPushed(
        GenerateReportExport::class,
        function (GenerateReportExport $job) use (
            $export,
            &$queuedJob
        ): bool {
            $queuedJob = $job;

            return $job->exportRequestId === $export->id
                && $job->queue === 'report-exports';
        }
    );

    Queue::assertPushed(GenerateReportExport::class, 1);

    expect($queuedJob)->toBeInstanceOf(
        GenerateReportExport::class
    );

    // Step 3: Confirm the request is initially pending.
    $this->actingAs($staff)
        ->getJson(route('reports.exports.show', $uuid))
        ->assertOk()
        ->assertJsonPath('data.status', 'pending');

    // Step 4: Run the job using the real document generator.
    $queuedJob->handle(
        app(ReportExportFileGenerator::class)
    );

    $export->refresh();

    expect($export->status)
        ->toBe(ReportExportRequest::STATUS_COMPLETED)
        ->and($export->storage_disk)->toBe('local')
        ->and($export->storage_path)->toBe(
            'report-exports/'
                .$uuid
                .'/'
                .$queuedJob->processingToken
                .'/report.'
                .$format
        )
        ->and($export->completed_at)->not->toBeNull()
        ->and($export->expires_at)->not->toBeNull();

    Storage::disk('local')->assertExists(
        $export->storage_path
    );

    $content = Storage::disk('local')->get(
        $export->storage_path
    );

    expect($content)
        ->toBeString()
        ->not->toBeEmpty();

    // PDF begins with %PDF; XLSX is a ZIP-based format.
    expect(str_starts_with($content, $signature))->toBeTrue();

    // Step 5: Check the completed status.
    $this->actingAs($staff)
        ->getJson(route('reports.exports.show', $uuid))
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonMissingPath('data.storage_path');

    // Step 6: Download using the protected application route.
    $download = $this->actingAs($staff)->get(
        route('reports.exports.download', $uuid)
    );

    $download->assertOk()
        ->assertDownload(
            'academic-attendance-report.'.$format
        );

    // Step 7: Confirm request and download audit events.
    $this->assertDatabaseHas('audit_logs', [
        'event' => 'reports.export.requested',
        'user_id' => $staff->id,
        'auditable_id' => $export->id,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'reports.export.downloaded',
        'user_id' => $staff->id,
        'auditable_id' => $export->id,
    ]);
})->with([
    'attendance PDF' => ['pdf', '%PDF'],
    'attendance XLSX' => ['xlsx', 'PK'],
]);
