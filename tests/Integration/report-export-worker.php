<?php

declare(strict_types=1);

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Integration\Fixtures\BlockingReportExportJob;
use Tests\Integration\Fixtures\TimeoutReportExportJob;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';

$app->make(Kernel::class)->bootstrap();

function integrationAssert(
    bool $condition,
    string $message
): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function integrationRoot(): string
{
    integrationAssert(
        getenv('CI') === 'true'
            && getenv('RUN_REPORT_EXPORT_INTEGRATION') === '1',
        'Linux CI integration mode is required.'
    );

    $root = realpath(
        getenv('REPORT_EXPORT_INTEGRATION_ROOT') ?: ''
    );

    $runnerTemp = realpath(getenv('RUNNER_TEMP') ?: '');

    integrationAssert(
        $root !== false
            && $runnerTemp !== false
            && str_starts_with(
                $root,
                $runnerTemp.DIRECTORY_SEPARATOR
            ),
        'Integration root must be inside RUNNER_TEMP.'
    );

    $database = realpath(
        config('database.connections.sqlite.database')
    );

    $storage = realpath(
        config('filesystems.disks.local.root')
    );

    integrationAssert(
        config('app.env') === 'testing'
            && config('database.default') === 'sqlite'
            && $database === realpath($root.'/database.sqlite')
            && $storage === realpath($root.'/storage/app/private')
            && config('queue.default') === 'database'
            && config('queue.connections.database.table') === 'jobs'
            && (int) config('queue.connections.database.retry_after') === 90,
        'Integration environment is not isolated.'
    );

    return $root;
}

function seedExport(string $root): void
{
    $fixturePath = $root.'/export-fixture.json';

    integrationAssert(
        ! file_exists($fixturePath),
        'Integration fixture already exists.'
    );

    integrationAssert(
        DB::table('jobs')->count() === 0,
        'The integration queue must start empty.'
    );

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    GenerateReportExport::dispatch($export->id);

    integrationAssert(
        DB::table('jobs')
            ->where('queue', 'report-exports')
            ->count() === 1,
        'Expected one real database-queued export job.'
    );

    integrationAssert(
        $export->fresh()->status
            === ReportExportRequest::STATUS_PENDING,
        'Export should remain pending before the worker runs.'
    );

    $written = file_put_contents(
        $fixturePath,
        json_encode(
            ['uuid' => $export->uuid],
            JSON_THROW_ON_ERROR
        ),
        LOCK_EX
    );

    integrationAssert(
        $written !== false,
        'Could not save integration fixture reference.'
    );

    echo "PASS: Synthetic export created and queued.\n";
}

function verifyExport(string $root): void
{
    $fixturePath = $root.'/export-fixture.json';

    integrationAssert(
        is_file($fixturePath),
        'Integration fixture reference is missing.'
    );

    $fixture = json_decode(
        file_get_contents($fixturePath),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_COMPLETED,
        'Export did not reach completed status.'
    );

    integrationAssert(
        is_string($export->processing_token)
            && $export->processing_token !== '',
        'The completed export has no processing token.'
    );

    $expectedPath = 'report-exports/'
        .$export->uuid
        .'/'
        .$export->processing_token
        .'/report.pdf';

    integrationAssert(
        $export->storage_disk === 'local'
            && $export->storage_path === $expectedPath,
        'Unexpected private export metadata.'
    );

    $disk = Storage::disk('local');

    integrationAssert(
        $disk->exists($expectedPath),
        'Generated PDF is missing from private storage.'
    );

    $content = $disk->get($expectedPath);

    integrationAssert(
        is_string($content)
            && str_starts_with($content, '%PDF-')
            && str_contains($content, '%%EOF'),
        'Generated report is not a recognizable PDF.'
    );

    integrationAssert(
        ! Storage::disk('public')->exists($expectedPath),
        'Generated PDF must not exist on the public disk.'
    );

    integrationAssert(
        $export->completed_at !== null
            && $export->expires_at !== null,
        'Completion timestamps are missing.'
    );

    integrationAssert(
        DB::table('jobs')->count() === 0,
        'The completed job remains in the queue.'
    );

    integrationAssert(
        DB::table('failed_jobs')->count() === 0,
        'Unexpected failed queue jobs.'
    );

    integrationAssert(
        DB::table('audit_logs')
            ->where('event', 'reports.export.generated')
            ->where('auditable_id', $export->id)
            ->count() === 1,
        'Expected exactly one export-generation audit event.'
    );

    echo "PASS: Worker completed export securely.\n";
}

function seedRevokedExport(string $root): void
{
    $fixturePath = $root.'/revoked-export-fixture.json';

    integrationAssert(
        ! file_exists($fixturePath),
        'Revoked export fixture already exists.'
    );

    integrationAssert(
        DB::table('jobs')->count() === 0,
        'Queue must be empty before the revoked-access test.'
    );

    integrationAssert(
        DB::table('failed_jobs')->count() === 0,
        'Failed-job table must initially be empty.'
    );

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    GenerateReportExport::dispatch($export->id);

    integrationAssert(
        DB::table('jobs')
            ->where('queue', 'report-exports')
            ->count() === 1,
        'Expected exactly one queued export.'
    );

    // Revoke eligibility before the separate worker executes.
    $staff->update(['is_active' => false]);

    integrationAssert(
        $export->fresh()->status
            === ReportExportRequest::STATUS_PENDING,
        'Export must remain pending until claimed.'
    );

    integrationAssert(
        file_put_contents(
            $fixturePath,
            json_encode(
                ['uuid' => $export->uuid],
                JSON_THROW_ON_ERROR
            ),
            LOCK_EX
        ) !== false,
        'Could not save the revoked-access fixture.'
    );

    echo "PASS: Export queued and requester deactivated.\n";
}

function verifyRevokedExport(string $root): void
{
    $fixturePath = $root.'/revoked-export-fixture.json';

    integrationAssert(
        is_file($fixturePath),
        'Revoked-access fixture is missing.'
    );

    $fixture = json_decode(
        file_get_contents($fixturePath),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_FAILED,
        'Revoked export must reach failed status.'
    );

    integrationAssert(
        $export->failure_message === 'Report generation failed.',
        'Failure message must remain safe.'
    );

    integrationAssert(
        $export->storage_disk === null
            && $export->storage_path === null,
        'Failed export must not expose storage metadata.'
    );

    integrationAssert(
        $export->completed_at === null
            && $export->expires_at === null,
        'Failed export must not have completion metadata.'
    );

    $exportDirectory = 'report-exports/'.$export->uuid;

    integrationAssert(
        count(Storage::disk('local')->allFiles($exportDirectory)) === 0,
        'Failed export must not leave a generated file.'
    );

    integrationAssert(
        DB::table('jobs')->count() === 0,
        'Failed export must no longer be queued.'
    );

    integrationAssert(
        DB::table('failed_jobs')->count() === 1,
        'Expected one failed queue job.'
    );

    integrationAssert(
        DB::table('audit_logs')
            ->where('event', 'reports.export.generated')
            ->where('auditable_id', $export->id)
            ->count() === 0,
        'Failed export must not have a generation audit.'
    );

    echo "PASS: Revoked export failed safely.\n";
}

function seedStaleExport(string $root): void
{
    $fixturePath = $root.'/stale-export-fixture.json';

    integrationAssert(
        ! file_exists($fixturePath),
        'Stale fixture already exists.'
    );

    integrationAssert(
        DB::table('jobs')->count() === 0,
        'Queue must be empty before stale recovery.'
    );

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $token = (string) Str::uuid();

    // Simulate the persisted state after a worker disappears.
    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PROCESSING,
        'processing_token' => $token,
        'started_at' => now()->subMinutes(31),
        'storage_disk' => null,
        'storage_path' => null,
    ]);

    $path = 'report-exports/'
        .$export->uuid
        .'/'
        .$token
        .'/report.pdf';

    integrationAssert(
        Storage::disk('local')->put(
            $path,
            '%PDF-1.4 synthetic incomplete file'
        ),
        'Could not create the synthetic orphaned file.'
    );

    integrationAssert(
        file_put_contents(
            $fixturePath,
            json_encode([
                'uuid' => $export->uuid,
                'path' => $path,
            ], JSON_THROW_ON_ERROR),
            LOCK_EX
        ) !== false,
        'Could not save stale fixture.'
    );

    echo "PASS: Stale processing state prepared.\n";
}

function readStaleFixture(string $root): array
{
    $path = $root.'/stale-export-fixture.json';

    integrationAssert(
        is_file($path),
        'Stale fixture is missing.'
    );

    return json_decode(
        file_get_contents($path),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
}

function verifyStaleDryRun(string $root): void
{
    $fixture = readStaleFixture($root);

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_PROCESSING,
        'Dry-run unexpectedly changed export status.'
    );

    integrationAssert(
        Storage::disk('local')->exists($fixture['path']),
        'Dry-run unexpectedly deleted the file.'
    );

    echo "PASS: Dry-run preserved state and file.\n";
}

function verifyStaleRecovery(string $root): void
{
    $fixture = readStaleFixture($root);

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_FAILED,
        'Stale export was not marked failed.'
    );

    integrationAssert(
        $export->failure_message === 'Report generation failed.',
        'Stale export has an unexpected failure message.'
    );

    integrationAssert(
        $export->storage_disk === null
            && $export->storage_path === null
            && $export->completed_at === null
            && $export->expires_at === null,
        'Stale export retained completion or storage metadata.'
    );

    integrationAssert(
        ! Storage::disk('local')->exists($fixture['path']),
        'Orphaned private file was not removed.'
    );

    integrationAssert(
        Storage::disk('local')
            ->allFiles('report-exports/'.$export->uuid) === [],
        'Other private files remain for this export.'
    );

    integrationAssert(
        DB::table('audit_logs')
            ->where('event', 'reports.export.generated')
            ->where('auditable_id', $export->id)
            ->count() === 0,
        'Stale export must not have a generation audit.'
    );

    echo "PASS: Stale export recovered securely.\n";
}

function seedInterruptedExport(string $root): void
{
    $fixturePath = $root.'/interrupted-export-fixture.json';

    integrationAssert(
        ! file_exists($fixturePath),
        'Interrupted fixture already exists.'
    );

    integrationAssert(
        DB::table('jobs')->count() === 0,
        'Queue must be empty before interruption testing.'
    );

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $token = (string) Str::uuid();

    $path = 'report-exports/'
        .$export->uuid
        .'/'
        .$token
        .'/report.pdf';

    BlockingReportExportJob::dispatch(
        $export->id,
        $token
    );

    integrationAssert(
        DB::table('jobs')
            ->where('queue', 'report-exports')
            ->count() === 1,
        'Expected one queued blocking test job.'
    );

    integrationAssert(
        file_put_contents(
            $fixturePath,
            json_encode([
                'uuid' => $export->uuid,
                'path' => $path,
            ], JSON_THROW_ON_ERROR),
            LOCK_EX
        ) !== false,
        'Could not write interruption fixture.'
    );

    echo "PASS: Blocking job queued.\n";
}

function verifyInterruptedExport(string $root): void
{
    $fixturePath = $root.'/interrupted-export-fixture.json';

    integrationAssert(
        is_file($fixturePath),
        'Interruption fixture is missing.'
    );

    $fixture = json_decode(
        file_get_contents($fixturePath),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        is_file($root.'/worker-started.marker'),
        'Worker did not reach its processing checkpoint.'
    );

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_PROCESSING,
        'Interrupted export should remain processing.'
    );

    integrationAssert(
        Storage::disk('local')->exists($fixture['path']),
        'Expected an incomplete private test file.'
    );

    integrationAssert(
        $export->storage_disk === null
            && $export->storage_path === null
            && $export->completed_at === null
            && $export->expires_at === null,
        'Interrupted export incorrectly exposes completed output.'
    );

    integrationAssert(
        DB::table('audit_logs')
            ->where('event', 'reports.export.generated')
            ->where('auditable_id', $export->id)
            ->count() === 0,
        'Interrupted export must not have a generation audit.'
    );

    echo "PASS: Interrupted worker left no completed export.\n";
}

function ageInterruptedExport(string $root): void
{
    $fixturePath = $root.'/interrupted-export-fixture.json';

    integrationAssert(
        is_file($fixturePath),
        'Interruption fixture is missing.'
    );

    $fixture = json_decode(
        file_get_contents($fixturePath),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_PROCESSING,
        'Only an interrupted processing export can be aged.'
    );

    integrationAssert(
        is_file($root.'/worker-started.marker'),
        'The worker never reached its processing checkpoint.'
    );

    integrationAssert(
        Storage::disk('local')->exists($fixture['path']),
        'Expected incomplete output is missing.'
    );

    integrationAssert(
        $export->storage_path === null
            && $export->completed_at === null,
        'Interrupted export unexpectedly completed.'
    );

    // Simulate the passage of the recovery threshold
    // after the worker has actually been terminated.
    $export->update([
        'started_at' => now()->subMinutes(31),
    ]);

    echo "PASS: Interrupted export is eligible for cleanup.\n";
}

function verifyInterruptedRecovery(string $root): void
{
    $fixturePath = $root.'/interrupted-export-fixture.json';

    integrationAssert(
        is_file($fixturePath),
        'Interruption fixture is missing.'
    );

    $fixture = json_decode(
        file_get_contents($fixturePath),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_FAILED,
        'Interrupted export was not recovered.'
    );

    integrationAssert(
        $export->failure_message === 'Report generation failed.',
        'Recovery must store a safe failure message.'
    );

    integrationAssert(
        $export->storage_disk === null
            && $export->storage_path === null
            && $export->completed_at === null
            && $export->expires_at === null,
        'Recovered export retained completion metadata.'
    );

    integrationAssert(
        ! Storage::disk('local')->exists($fixture['path']),
        'Incomplete private file was not removed.'
    );

    integrationAssert(
        Storage::disk('local')
            ->allFiles('report-exports/'.$export->uuid) === [],
        'Recovered export still has private files.'
    );

    integrationAssert(
        DB::table('audit_logs')
            ->where('event', 'reports.export.generated')
            ->where('auditable_id', $export->id)
            ->count() === 0,
        'Interrupted export must not have a generation audit.'
    );

    echo "PASS: Interrupted worker state recovered securely.\n";
}

function expireInterruptedReservation(string $root): void
{
    $fixturePath = $root.'/interrupted-export-fixture.json';

    integrationAssert(
        is_file($fixturePath),
        'Interrupted export fixture is missing.'
    );

    $fixture = json_decode(
        file_get_contents($fixturePath),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_FAILED,
        'Export must be recovered before testing redelivery.'
    );

    integrationAssert(
        ! Storage::disk('local')->exists($fixture['path']),
        'Recovered export still has an incomplete file.'
    );

    $jobs = DB::table('jobs')
        ->where('queue', 'report-exports')
        ->get();

    integrationAssert(
        $jobs->count() === 1,
        'Expected exactly one reserved job after interruption.'
    );

    $job = $jobs->first();

    integrationAssert(
        $job->reserved_at !== null
            && $job->attempts === 1,
        'Expected a reserved job with one attempted delivery.'
    );

    $retryAfter = (int) config(
        'queue.connections.database.retry_after'
    );

    integrationAssert(
        $retryAfter === 90,
        'Unexpected database queue retry interval.'
    );

    // Advance only this isolated queue record's reservation.
    $updated = DB::table('jobs')
        ->where('id', $job->id)
        ->where('queue', 'report-exports')
        ->whereNotNull('reserved_at')
        ->update([
            'reserved_at' => time() - $retryAfter - 5,
        ]);

    integrationAssert(
        $updated === 1,
        'Could not advance the interrupted job reservation.'
    );

    echo "PASS: Interrupted reservation is eligible for redelivery.\n";
}

function verifyInterruptedRedelivery(string $root): void
{
    $fixturePath = $root.'/interrupted-export-fixture.json';

    integrationAssert(
        is_file($fixturePath),
        'Interruption fixture is missing.'
    );

    $fixture = json_decode(
        file_get_contents($fixturePath),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_FAILED,
        'Redelivery unexpectedly changed recovered export status.'
    );

    integrationAssert(
        $export->failure_message === 'Report generation failed.',
        'Recovered export failure message changed.'
    );

    integrationAssert(
        $export->storage_disk === null
            && $export->storage_path === null
            && $export->completed_at === null
            && $export->expires_at === null,
        'Recovered export acquired completion metadata.'
    );

    integrationAssert(
        ! Storage::disk('local')->exists($fixture['path']),
        'Redelivery recreated incomplete output.'
    );

    integrationAssert(
        Storage::disk('local')
            ->allFiles('report-exports/'.$export->uuid) === [],
        'Unexpected private files exist after redelivery.'
    );

    integrationAssert(
        DB::table('jobs')
            ->where('queue', 'report-exports')
            ->count() === 0,
        'The expired reserved job was not consumed.'
    );

    integrationAssert(
        DB::table('audit_logs')
            ->where('event', 'reports.export.generated')
            ->where('auditable_id', $export->id)
            ->count() === 0,
        'Recovered export must not have a generation audit.'
    );

    echo "PASS: Expired reservation cannot regenerate recovered export.\n";
}

function seedTimeoutExport(string $root): void
{
    $fixturePath = $root.'/timeout-export-fixture.json';
    $marker = $root.'/worker-started.marker';

    integrationAssert(
        ! file_exists($fixturePath),
        'Timeout fixture already exists.'
    );

    integrationAssert(
        DB::table('jobs')->count() === 0,
        'Queue must be empty before timeout testing.'
    );

    // A previous interruption test used the same marker.
    if (is_file($marker)) {
        integrationAssert(
            unlink($marker),
            'Could not clear the previous worker marker.'
        );
    }

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $token = (string) Str::uuid();

    $path = 'report-exports/'
        .$export->uuid
        .'/'
        .$token
        .'/report.pdf';

    $failedBefore = DB::table('failed_jobs')->count();

    TimeoutReportExportJob::dispatch(
        $export->id,
        $token
    );

    integrationAssert(
        DB::table('jobs')
            ->where('queue', 'report-exports')
            ->count() === 1,
        'Expected one queued timeout job.'
    );

    integrationAssert(
        file_put_contents(
            $fixturePath,
            json_encode([
                'uuid' => $export->uuid,
                'path' => $path,
                'failed_before' => $failedBefore,
            ], JSON_THROW_ON_ERROR),
            LOCK_EX
        ) !== false,
        'Could not write timeout fixture.'
    );

    echo "PASS: Timeout test job queued.\n";
}

function verifyTimeoutExport(string $root): void
{
    $fixturePath = $root.'/timeout-export-fixture.json';

    integrationAssert(
        is_file($fixturePath),
        'Timeout fixture is missing.'
    );

    $fixture = json_decode(
        file_get_contents($fixturePath),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        is_file($root.'/worker-started.marker'),
        'Timeout worker never reached its blocking checkpoint.'
    );

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_FAILED,
        'Timed-out export was not marked failed.'
    );

    integrationAssert(
        $export->failure_message === 'Report generation failed.',
        'Timed-out export has an unsafe failure message.'
    );

    integrationAssert(
        $export->storage_disk === null
            && $export->storage_path === null
            && $export->completed_at === null
            && $export->expires_at === null,
        'Timed-out export retained completion metadata.'
    );

    integrationAssert(
        ! Storage::disk('local')->exists($fixture['path']),
        'Timeout failed to remove incomplete output.'
    );

    integrationAssert(
        Storage::disk('local')
            ->allFiles('report-exports/'.$export->uuid) === [],
        'Timed-out export still has private files.'
    );

    integrationAssert(
        DB::table('jobs')->count() === 0,
        'Timed-out job remains in the active queue.'
    );

    integrationAssert(
        DB::table('failed_jobs')->count()
            === $fixture['failed_before'] + 1,
        'Expected exactly one new failed queue job.'
    );

    integrationAssert(
        DB::table('audit_logs')
            ->where('event', 'reports.export.generated')
            ->where('auditable_id', $export->id)
            ->count() === 0,
        'Timed-out export must not have a generation audit.'
    );

    echo "PASS: Laravel timeout failed the job securely.\n";
}

function seedChromeExport(string $root): void
{
    integrationAssert(
        config('report-exports.pdf_renderer') === 'chrome',
        'Chromium renderer must be selected.'
    );

    $fixturePath = $root.'/chrome-export-fixture.json';

    integrationAssert(
        ! file_exists($fixturePath),
        'Chromium fixture already exists.'
    );

    integrationAssert(
        DB::table('jobs')->count() === 0,
        'Queue must be empty before Chromium testing.'
    );

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $failedBefore = DB::table('failed_jobs')->count();

    GenerateReportExport::dispatch($export->id);

    integrationAssert(
        DB::table('jobs')
            ->where('queue', 'report-exports')
            ->count() === 1,
        'Expected one Chromium export job.'
    );

    integrationAssert(
        $export->fresh()->status
            === ReportExportRequest::STATUS_PENDING,
        'Chromium export must remain pending before processing.'
    );

    integrationAssert(
        file_put_contents(
            $fixturePath,
            json_encode([
                'uuid' => $export->uuid,
                'failed_before' => $failedBefore,
            ], JSON_THROW_ON_ERROR),
            LOCK_EX
        ) !== false,
        'Could not save Chromium fixture.'
    );

    echo "PASS: Chromium export queued.\n";
}

function verifyChromeExport(string $root): void
{
    integrationAssert(
        config('report-exports.pdf_renderer') === 'chrome',
        'Chromium renderer must remain selected.'
    );

    $fixturePath = $root.'/chrome-export-fixture.json';

    integrationAssert(
        is_file($fixturePath),
        'Chromium fixture is missing.'
    );

    $fixture = json_decode(
        file_get_contents($fixturePath),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $export = ReportExportRequest::query()
        ->where('uuid', $fixture['uuid'])
        ->firstOrFail();

    integrationAssert(
        $export->status === ReportExportRequest::STATUS_COMPLETED,
        'Chromium export did not complete.'
    );

    integrationAssert(
        is_string($export->processing_token)
            && $export->processing_token !== '',
        'Chromium export has no processing token.'
    );

    $path = 'report-exports/'
        .$export->uuid
        .'/'
        .$export->processing_token
        .'/report.pdf';

    integrationAssert(
        $export->storage_disk === 'local'
            && $export->storage_path === $path,
        'Chromium export has unexpected storage metadata.'
    );

    $disk = Storage::disk('local');

    integrationAssert(
        $disk->exists($path),
        'Chromium-generated PDF is missing.'
    );

    $content = $disk->get($path);

    integrationAssert(
        is_string($content)
            && str_starts_with($content, '%PDF-')
            && str_contains($content, '%%EOF')
            && strlen($content) > 1000,
        'Chromium did not produce a recognizable PDF.'
    );

    integrationAssert(
        ! Storage::disk('public')->exists($path),
        'Chromium PDF must not be publicly stored.'
    );

    integrationAssert(
        $export->completed_at !== null
            && $export->expires_at !== null,
        'Chromium completion timestamps are missing.'
    );

    integrationAssert(
        DB::table('jobs')->count() === 0,
        'Chromium job remains queued.'
    );

    integrationAssert(
        DB::table('failed_jobs')->count()
            === $fixture['failed_before'],
        'Chromium export produced an unexpected failed job.'
    );

    integrationAssert(
        DB::table('audit_logs')
            ->where('event', 'reports.export.generated')
            ->where('auditable_id', $export->id)
            ->count() === 1,
        'Expected exactly one Chromium export audit.'
    );

    echo "PASS: Chromium generated and stored a private PDF.\n";
}

try {
    $root = integrationRoot();

    match ($argv[1] ?? null) {
        'seed' => seedExport($root),
        'verify' => verifyExport($root),

        'seed-revoked' => seedRevokedExport($root),
        'verify-revoked' => verifyRevokedExport($root),

        'seed-stale' => seedStaleExport($root),
        'verify-stale-dry-run' => verifyStaleDryRun($root),
        'verify-stale-recovery' => verifyStaleRecovery($root),

        'seed-interrupted' => seedInterruptedExport($root),
        'verify-interrupted' => verifyInterruptedExport($root),
        'age-interrupted' => ageInterruptedExport($root),
        'verify-interrupted-recovery' => verifyInterruptedRecovery($root),
        'expire-interrupted-reservation' => expireInterruptedReservation($root),
        'verify-interrupted-redelivery' => verifyInterruptedRedelivery($root),

        'seed-timeout' => seedTimeoutExport($root),
        'verify-timeout' => verifyTimeoutExport($root),

        'seed-chrome' => seedChromeExport($root),
        'verify-chrome' => verifyChromeExport($root),

        default => throw new InvalidArgumentException(
            'Usage: php report-export-worker.php '
            .'[seed|verify|seed-revoked|verify-revoked|'
            .'seed-stale|verify-stale-dry-run|verify-stale-recovery|'
            .'seed-interrupted|verify-interrupted|'
            .'age-interrupted|verify-interrupted-recovery|'
            .'expire-interrupted-reservation|verify-interrupted-redelivery|'
            .'seed-timeout|verify-timeout|'
            .'seed-chrome|verify-chrome]'
        ),
    };
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        'FAIL: '.$exception->getMessage().PHP_EOL
    );

    exit(1);
}
