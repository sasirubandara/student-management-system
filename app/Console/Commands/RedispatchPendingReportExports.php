<?php

namespace App\Console\Commands;

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class RedispatchPendingReportExports extends Command
{
    protected $signature = 'reports:redispatch-pending
                            {--execute : Redispatch eligible pending requests}';

    protected $description = 'Recover pending report export requests that may not have reached the queue';

    private const MINIMUM_AGE_MINUTES = 10;

    private const BATCH_LIMIT = 100;

    public function handle(): int
    {
        $cutoff = now()->subMinutes(
            self::MINIMUM_AGE_MINUTES
        );

        $query = ReportExportRequest::query()
            ->where(
                'status',
                ReportExportRequest::STATUS_PENDING
            )
            ->where('created_at', '<=', $cutoff);

        if (! $this->option('execute')) {
            $this->info('Dry run: no jobs dispatched.');
            $this->line(
                'Eligible pending requests: '.$query->count()
            );

            return self::SUCCESS;
        }

        // Prevent accidental synchronous execution of expensive
        // report generation when the queue is misconfigured.
        if (config('queue.default') !== 'database') {
            $this->error(
                'Recovery requires the database queue connection.'
            );

            return self::FAILURE;
        }

        $candidates = $query
            ->orderBy('id')
            ->limit(self::BATCH_LIMIT)
            ->get(['id']);

        $dispatched = 0;
        $failures = 0;

        foreach ($candidates as $candidate) {
            // Recheck eligibility because the original scan
            // may become stale while the command runs.
            $eligible = ReportExportRequest::query()
                ->whereKey($candidate->id)
                ->where(
                    'status',
                    ReportExportRequest::STATUS_PENDING
                )
                ->where('created_at', '<=', $cutoff)
                ->exists();

            if (! $eligible) {
                continue;
            }

            try {
                GenerateReportExport::dispatch($candidate->id);

                $dispatched++;
            } catch (Throwable $exception) {
                $failures++;

                Log::error('Report export redispatch failed.', [
                    'report_export_request_id' => $candidate->id,
                    'exception_type' => $exception::class,
                ]);
            }
        }

        $this->info("Jobs redispatched: {$dispatched}");
        $this->line("Dispatch failures: {$failures}");

        if ($failures > 0) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
