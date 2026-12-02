<?php

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;

it('provides a database queue connection for report exports', function (): void {
    $database = config('queue.connections.database');

    expect($database)
        ->toBeArray()
        ->and($database['driver'] ?? null)
        ->toBe('database')
        ->and($database['table'] ?? null)
        ->toBe('jobs');
});

it('configures the export job for one processing attempt', function (): void {
    $job = new GenerateReportExport(123);

    expect($job->tries)
        ->toBe(1)
        ->and($job->failOnTimeout)->toBeTrue()
        ->and($job->queue)->toBe('report-exports');
});

it('keeps the job timeout below the database retry interval', function (): void {
    $job = new GenerateReportExport(123);

    $retryAfter = config(
        'queue.connections.database.retry_after'
    );

    expect($retryAfter)
        ->toBeInt()
        ->toBeGreaterThan($job->timeout);
});

it('assigns a unique processing token to each job', function (): void {
    $first = new GenerateReportExport(123);
    $second = new GenerateReportExport(123);

    expect($first->processingToken)
        ->not->toBe($second->processingToken);
});

it('defines the report export processing states', function (): void {
    expect([
        ReportExportRequest::STATUS_PENDING,
        ReportExportRequest::STATUS_PROCESSING,
        ReportExportRequest::STATUS_COMPLETED,
        ReportExportRequest::STATUS_FAILED,
        ReportExportRequest::STATUS_EXPIRED,
    ])->toHaveCount(5);
});
