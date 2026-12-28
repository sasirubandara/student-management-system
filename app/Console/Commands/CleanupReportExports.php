<?php

namespace App\Console\Commands;

use App\Models\ReportExportRequest;
use App\Services\PrivateStorageMutation;
use App\Services\ProductionSchedulerConfiguration;
use App\Services\Reports\ReportExportPath;
use App\Services\Reports\ReportMaintenanceCoordinator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class CleanupReportExports extends Command
{
    protected $signature = 'reports:cleanup-exports
                            {--execute : Apply recovery and cleanup changes}';

    protected $description = 'Recover stale report exports and remove expired private files';

    private const STALE_AFTER_MINUTES = 30;

    public function handle(ProductionSchedulerConfiguration $policy, ReportMaintenanceCoordinator $coordinator): int
    {
        try {
            if (! $this->option('execute')) {
                return $this->recover($coordinator);
            }

            if ($policy->isProduction() && ($violations = [...$policy->maintenanceViolations(false), ...app(PrivateStorageMutation::class)->configurationViolations()]) !== []) {
                foreach ($violations as $label => $message) {
                    $this->error($label.': '.$message);
                }

                return self::FAILURE;
            }

            $status = $coordinator->run(fn (): int => $this->recover($coordinator));

            if ($status === null) {
                $this->info('Report maintenance is already running.');

                return self::SUCCESS;
            }

            return $status;
        } catch (Throwable) {
            $this->error('REPORT_RECOVERY_FAILED: Report cleanup could not complete; verify database and private storage availability.');

            return self::FAILURE;
        }
    }

    private function recover(ReportMaintenanceCoordinator $coordinator): int
    {
        $now = now();
        $cutoff = $now->copy()->subMinutes(
            self::STALE_AFTER_MINUTES
        );

        $staleQuery = ReportExportRequest::query()
            ->where('status', ReportExportRequest::STATUS_PROCESSING)
            ->whereNotNull('started_at')
            ->where('started_at', '<=', $cutoff);

        $expiredQuery = ReportExportRequest::query()
            ->where('status', ReportExportRequest::STATUS_COMPLETED)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now);

        if (! $this->option('execute')) {
            $this->info('Dry run: no changes made.');
            $this->line(
                'Stale processing requests: '.$staleQuery->count()
            );
            $this->line(
                'Newly expired requests: '.$expiredQuery->count()
            );

            return self::SUCCESS;
        }

        $recovered = 0;
        $expired = 0;
        $cleaned = 0;
        $cleanupFailures = 0;
        $deferred = 0;

        $staleQuery->chunkById(100, function ($exports) use (
            $cutoff,
            &$recovered
        ): void {
            foreach ($exports as $export) {
                $updated = ReportExportRequest::query()
                    ->whereKey($export->id)
                    ->where(
                        'status',
                        ReportExportRequest::STATUS_PROCESSING
                    )
                    ->where('started_at', '<=', $cutoff)
                    ->update([
                        'status' => ReportExportRequest::STATUS_FAILED,
                        'failure_message' => 'Report generation failed.',
                        'storage_disk' => null,
                        'storage_path' => null,
                        'completed_at' => null,
                        'expires_at' => null,
                    ]);

                $recovered += $updated;
            }
        });

        $expiredQuery->chunkById(100, function ($exports) use (
            $now,
            &$expired
        ): void {
            foreach ($exports as $export) {
                $updated = ReportExportRequest::query()
                    ->whereKey($export->id)
                    ->where(
                        'status',
                        ReportExportRequest::STATUS_COMPLETED
                    )
                    ->where('expires_at', '<=', $now)
                    ->update([
                        'status' => ReportExportRequest::STATUS_EXPIRED,
                    ]);

                $expired += $updated;
            }
        });

        // Also retry cleanup left incomplete by earlier runs.
        ReportExportRequest::query()
            ->whereIn('status', [
                ReportExportRequest::STATUS_FAILED,
                ReportExportRequest::STATUS_EXPIRED,
            ])
            ->chunkById(100, function ($exports) use (
                $coordinator,
                &$cleaned,
                &$cleanupFailures,
                &$deferred
            ): void {
                foreach ($exports as $export) {
                    // Defer irreversible changes until the state commits.
                    $registering = true;
                    $executed = false;

                    DB::afterCommit(function () use ($export, $coordinator, &$registering, &$executed, &$cleaned, &$cleanupFailures): void {
                        $executed = true;

                        if ($registering) {
                            if ($this->removePrivateFile($export)) {
                                $cleaned++;
                            } else {
                                $cleanupFailures++;
                            }

                            return;
                        }

                        // The command's lease was released. Reacquire it
                        // or leave the row available for a later retry.
                        try {
                            $coordinator->run(fn (): int => $this->removePrivateFile($export) ? self::SUCCESS : self::FAILURE);
                        } catch (Throwable) {
                            $this->warnCleanup($export->id);
                        }
                    });

                    $registering = false;

                    if (! $executed) {
                        $deferred++;
                    }

                    unset($registering, $executed);
                }
            });

        $this->info("Recovered stale requests: {$recovered}");
        $this->info("Newly expired requests: {$expired}");
        $this->info("Cleanup checks completed: {$cleaned}");

        if ($deferred > 0) {
            $this->info("Cleanup checks deferred until commit: {$deferred}");
        }

        if ($cleanupFailures > 0) {
            $this->warn(
                "File cleanup failures: {$cleanupFailures}"
            );

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function removePrivateFile(
        ReportExportRequest $export
    ): bool {
        try {
            return DB::transaction(function () use ($export): bool {
                $current = ReportExportRequest::query()
                    ->whereKey($export->id)
                    ->lockForUpdate()
                    ->first();

                if ($current === null || $current->uuid !== $export->uuid
                    || $current->processing_token !== $export->processing_token
                    || $current->status !== $export->status) {
                    return true;
                }

                // Never clean up a request that has become active
                // or completed since the cleanup scan began.
                if (! in_array($current->status, [
                    ReportExportRequest::STATUS_FAILED,
                    ReportExportRequest::STATUS_EXPIRED,
                ], true)) {
                    return true;
                }

                $directory = ReportExportPath::directory(
                    $current->uuid
                );

                app(PrivateStorageMutation::class)->removeReportDirectory(
                    $directory,
                    static fn (string $file): bool => ReportExportPath::isFileInDirectory($directory, $file),
                );

                if (! $current->update([
                    'storage_disk' => null,
                    'storage_path' => null,
                ]) || $current->refresh()->storage_disk !== null || $current->storage_path !== null) {
                    throw new RuntimeException('Report cleanup metadata could not be persisted.');
                }

                return true;
            });
        } catch (Throwable) {
            $this->warnCleanup($export->id);

            return false;
        }
    }

    private function warnCleanup(int $exportId): void
    {
        rescue(static fn () => Log::warning('Report export cleanup failed.', [
            'report_export_request_id' => $exportId,
        ]), report: false);
    }
}
