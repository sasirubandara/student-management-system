<?php

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

function makeRecoveryTestExport(
    string $status,
    int $minutesOld
): ReportExportRequest {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = ReportExportRequest::create([
        'requested_by' => $user->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => $status,
    ]);

    // Set the creation time without relying on model fillable rules.
    DB::table('report_export_requests')
        ->where('id', $export->id)
        ->update([
            'created_at' => now()->subMinutes($minutesOld),
        ]);

    return $export->fresh();
}

beforeEach(function (): void {
    Queue::fake();

    config()->set('queue.default', 'database');
});

it('does not dispatch jobs during a dry run', function (): void {
    $export = makeRecoveryTestExport(
        ReportExportRequest::STATUS_PENDING,
        20
    );

    $this->artisan('reports:redispatch-pending')
        ->assertExitCode(0);

    Queue::assertNothingPushed();

    expect($export->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_PENDING);
});

it('redispatches an old pending export', function (): void {
    $export = makeRecoveryTestExport(
        ReportExportRequest::STATUS_PENDING,
        20
    );

    $this->artisan('reports:redispatch-pending', [
        '--execute' => true,
    ])->assertExitCode(0);

    Queue::assertPushed(
        GenerateReportExport::class,
        function (GenerateReportExport $job) use (
            $export
        ): bool {
            return $job->exportRequestId === $export->id
                && $job->queue === 'report-exports';
        }
    );

    Queue::assertPushed(GenerateReportExport::class, 1);

    expect($export->fresh()->status)
        ->toBe(ReportExportRequest::STATUS_PENDING);
});

it('does not redispatch recently created requests', function (): void {
    makeRecoveryTestExport(
        ReportExportRequest::STATUS_PENDING,
        2
    );

    $this->artisan('reports:redispatch-pending', [
        '--execute' => true,
    ])->assertExitCode(0);

    Queue::assertNothingPushed();
});

it('does not redispatch non-pending requests', function (): void {
    foreach ([
        ReportExportRequest::STATUS_PROCESSING,
        ReportExportRequest::STATUS_COMPLETED,
        ReportExportRequest::STATUS_FAILED,
        ReportExportRequest::STATUS_EXPIRED,
    ] as $status) {
        makeRecoveryTestExport($status, 30);
    }

    $this->artisan('reports:redispatch-pending', [
        '--execute' => true,
    ])->assertExitCode(0);

    Queue::assertNothingPushed();
});

it('refuses to execute with a synchronous queue connection', function (): void {
    makeRecoveryTestExport(
        ReportExportRequest::STATUS_PENDING,
        20
    );

    config()->set('queue.default', 'sync');

    $this->artisan('reports:redispatch-pending', [
        '--execute' => true,
    ])->assertExitCode(1);

    Queue::assertNothingPushed();
});

it('limits redispatches to one hundred requests', function (): void {
    // Reuse one requester so the test remains inexpensive.
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    for ($index = 0; $index < 105; $index++) {
        $export = ReportExportRequest::create([
            'requested_by' => $user->id,
            'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
            'format' => ReportExportRequest::FORMAT_PDF,
            'filters' => [],
            'status' => ReportExportRequest::STATUS_PENDING,
        ]);

        DB::table('report_export_requests')
            ->where('id', $export->id)
            ->update([
                'created_at' => now()->subMinutes(20),
            ]);
    }

    $this->artisan('reports:redispatch-pending', [
        '--execute' => true,
    ])->assertExitCode(0);

    Queue::assertPushed(GenerateReportExport::class, 100);
});
