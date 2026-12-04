<?php

declare(strict_types=1);

namespace Tests\Integration\Fixtures;

use App\Models\ReportExportRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class BlockingReportExportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly int $exportId,
        public readonly string $processingToken
    ) {
        $this->onQueue('report-exports');
    }

    public function handle(): void
    {
        $root = getenv('REPORT_EXPORT_INTEGRATION_ROOT');
        $runnerTemp = getenv('RUNNER_TEMP');

        $resolvedRoot = is_string($root)
            ? realpath($root)
            : false;

        $resolvedRunner = is_string($runnerTemp)
            ? realpath($runnerTemp)
            : false;

        if (
            getenv('CI') !== 'true'
            || getenv('RUN_REPORT_EXPORT_INTEGRATION') !== '1'
            || $resolvedRoot === false
            || $resolvedRunner === false
            || ! str_starts_with(
                $resolvedRoot,
                $resolvedRunner.DIRECTORY_SEPARATOR
            )
        ) {
            throw new RuntimeException(
                'Blocking job is restricted to isolated Linux CI.'
            );
        }

        $export = ReportExportRequest::findOrFail(
            $this->exportId
        );

        $updated = ReportExportRequest::query()
            ->whereKey($export->id)
            ->where('status', ReportExportRequest::STATUS_PENDING)
            ->update([
                'status' => ReportExportRequest::STATUS_PROCESSING,
                'processing_token' => $this->processingToken,
                'started_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new RuntimeException(
                'Could not claim synthetic export.'
            );
        }

        $path = 'report-exports/'
            .$export->uuid
            .'/'
            .$this->processingToken
            .'/report.pdf';

        if (! Storage::disk('local')->put(
            $path,
            '%PDF-1.4 deliberately incomplete test file'
        )) {
            throw new RuntimeException(
                'Could not create incomplete test output.'
            );
        }

        $marker = $resolvedRoot.'/worker-started.marker';

        if (file_put_contents(
            $marker,
            'processing',
            LOCK_EX
        ) === false) {
            throw new RuntimeException(
                'Could not write worker readiness marker.'
            );
        }

        // CI will interrupt this dedicated test worker.
        // The worker's normal timeout is an additional safety bound.
        while (true) {
            usleep(200000);
        }
    }
}
