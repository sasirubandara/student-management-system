<?php

namespace App\Console\Commands;

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;
use App\Services\ProductionSchedulerConfiguration;
use App\Services\Reports\ReportExportQueueIndex;
use App\Services\Reports\ReportMaintenanceCoordinator;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

class RedispatchPendingReportExports extends Command
{
    protected $signature = 'reports:redispatch-pending
                            {--execute : Redispatch eligible pending requests}';

    protected $description = 'Recover pending report export requests that may not have reached the queue';

    private const MINIMUM_AGE_MINUTES = 10;

    private const BATCH_LIMIT = 100;

    public function handle(ProductionSchedulerConfiguration $policy, ReportMaintenanceCoordinator $coordinator): int
    {
        try {
            if ($this->option('execute')) {
                if ($policy->isProduction()) {
                    $violations = $policy->maintenanceViolations(true);

                    if ($violations !== []) {
                        foreach ($violations as $label => $message) {
                            $this->error($label.': '.$message);
                        }

                        return self::FAILURE;
                    }
                }

                // Never accidentally execute expensive jobs synchronously.
                if (config('queue.default') !== 'database' || config('queue.connections.database.driver') !== 'database'
                    || config('queue.connections.database.table') !== 'jobs') {
                    $this->error('Recovery requires the database queue connection.');

                    return self::FAILURE;
                }

                $status = $coordinator->run($this->recover(...));

                if ($status === null) {
                    $this->info('Report maintenance is already running.');

                    return self::SUCCESS;
                }

                return $status;
            }

            return $this->recover();
        } catch (Throwable) {
            $this->error('REPORT_RECOVERY_FAILED: Report redispatch could not complete; verify database and queue availability.');

            return self::FAILURE;
        }
    }

    private function recover(): int
    {
        $cutoff = now()->subMinutes(self::MINIMUM_AGE_MINUTES);

        $query = ReportExportRequest::query()
            ->where('status', ReportExportRequest::STATUS_PENDING)
            ->where('created_at', '<=', $cutoff);

        if (! $this->option('execute')) {
            $this->info('Dry run: no jobs dispatched.');
            $this->line('Eligible pending requests: '.$query->count());

            return self::SUCCESS;
        }

        // Outstanding jobs may remain queued longer than the unique lock's
        // lifetime. Read their identities once, including reserved jobs.
        $outstanding = new ReportExportQueueIndex;
        $outstanding->refresh();
        $unique = new UniqueLock(app(Repository::class));
        $dispatched = 0;
        $failures = 0;

        // Count only actual dispatch attempts towards the bound. Already
        // queued requests must not prevent progress to later candidates.
        foreach ($query->select('id')->lazyById(self::BATCH_LIMIT) as $candidate) {
            if ($dispatched + $failures >= self::BATCH_LIMIT) {
                break;
            }

            if ($outstanding->contains($candidate->id)) {
                continue;
            }

            $job = (new GenerateReportExport($candidate->id))->afterCommit();
            $acquired = false;

            try {
                // Share the native unique job lock with initial dispatch.
                $acquired = $unique->acquire($job);

                if (! $acquired) {
                    continue;
                }

                // Refresh rows added since the initial scan after obtaining
                // the shared job lock; do not enqueue newly outstanding work.
                $outstanding->refresh();

                if ($outstanding->contains($candidate->id)) {
                    $unique->release($job);

                    continue;
                }

                $eligible = ReportExportRequest::query()
                    ->whereKey($candidate->id)
                    ->where('status', ReportExportRequest::STATUS_PENDING)
                    ->where('created_at', '<=', $cutoff)
                    ->exists();

                if (! $eligible) {
                    $unique->release($job);

                    continue;
                }

                // Dispatch directly because the unique lock is already held.
                Bus::dispatch($job);
                $dispatched++;
            } catch (Throwable $exception) {
                if ($acquired) {
                    $unique->release($job);
                }

                $failures++;

                Log::error('Report export redispatch failed.', [
                    'report_export_request_id' => $candidate->id,
                    'exception_type' => $exception::class,
                ]);
            }
        }

        $this->info("Jobs redispatched: {$dispatched}");
        $this->line("Dispatch failures: {$failures}");

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
