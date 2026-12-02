<?php

use App\Models\ReportExportRequest;
use App\Models\User;
use Illuminate\Support\Str;

it('creates an export request with a unique UUID and pending status', function (): void {
    $user = User::factory()->create();

    $first = ReportExportRequest::create([
        'requested_by' => $user->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
    ]);

    $second = ReportExportRequest::create([
        'requested_by' => $user->id,
        'report_type' => ReportExportRequest::REPORT_EXAMINATION,
        'format' => ReportExportRequest::FORMAT_XLSX,
    ]);

    expect(Str::isUuid($first->uuid))->toBeTrue()
        ->and(Str::isUuid($second->uuid))->toBeTrue()
        ->and($first->uuid)->not->toBe($second->uuid)
        ->and($first->status)->toBe(
            ReportExportRequest::STATUS_PENDING
        );

    $this->assertDatabaseHas('report_export_requests', [
        'id' => $first->id,
        'uuid' => $first->uuid,
        'requested_by' => $user->id,
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);
});

it('stores report filters as structured data', function (): void {
    $user = User::factory()->create();

    $filters = [
        'academic_class_id' => 12,
        'subject_id' => 5,
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ];

    $export = ReportExportRequest::create([
        'requested_by' => $user->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_XLSX,
        'filters' => $filters,
    ]);

    expect($export->fresh()->filters)->toBe($filters);
});

it('belongs to the user who requested the export', function (): void {
    $user = User::factory()->create();

    $export = ReportExportRequest::create([
        'requested_by' => $user->id,
        'report_type' => ReportExportRequest::REPORT_STUDENT,
        'format' => ReportExportRequest::FORMAT_PDF,
    ]);

    expect($export->requestedBy)
        ->toBeInstanceOf(User::class)
        ->and($export->requestedBy->id)
        ->toBe($user->id);
});

it('tracks completed exports and expiration timestamps', function (): void {
    $user = User::factory()->create();

    $export = ReportExportRequest::create([
        'requested_by' => $user->id,
        'report_type' => ReportExportRequest::REPORT_EXAMINATION,
        'format' => ReportExportRequest::FORMAT_PDF,
    ]);

    $export->update([
        'status' => ReportExportRequest::STATUS_COMPLETED,
        'storage_disk' => 'local',
        'storage_path' => 'report-exports/example.pdf',
        'started_at' => now()->subMinute(),
        'completed_at' => now(),
        'expires_at' => now()->addDay(),
    ]);

    $stored = $export->fresh();

    expect($stored->status)->toBe(
        ReportExportRequest::STATUS_COMPLETED
    )
        ->and($stored->storage_disk)->toBe('local')
        ->and($stored->storage_path)->toBe(
            'report-exports/example.pdf'
        )
        ->and($stored->started_at)->not->toBeNull()
        ->and($stored->completed_at)->not->toBeNull()
        ->and($stored->expires_at)->not->toBeNull()
        ->and($stored->expires_at->isAfter(
            $stored->completed_at
        ))->toBeTrue();
});
