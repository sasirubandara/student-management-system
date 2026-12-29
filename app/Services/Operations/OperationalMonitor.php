<?php

namespace App\Services\Operations;

use App\Services\ProductionDatabaseConfiguration;
use App\Services\ProductionPrivateStorageConfiguration;
use App\Services\ProductionQueueConfiguration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class OperationalMonitor
{
    public function __construct(private readonly OperationalSignals $signals) {}

    public function checks(): array
    {
        $database = $this->probe(function (): bool {
            if (config('app.env') === 'production' && app(ProductionDatabaseConfiguration::class)->violations() !== []) {
                return false;
            }

            DB::select('SELECT 1');

            return true;
        });

        $cache = $this->probe(fn (): bool => $this->cacheProbe());
        $storage = $this->probe(function (): bool {
            if (config('app.env') === 'production' && app(ProductionPrivateStorageConfiguration::class)->violations(false) !== []) {
                return false;
            }

            $path = storage_path('app/private');

            return is_dir($path) && ! is_link($path) && is_readable($path) && is_writable($path);
        });

        $capacity = $this->measure(function (): string {
            $free = @disk_free_space(storage_path('app/private'));
            $minimum = $this->signals->threshold('minimum_disk_mb', 512, 1, 1048576);

            return $free === false ? 'unavailable' : ($free >= $minimum * 1048576 ? 'healthy' : 'degraded');
        });

        $databaseQueue = config('queue.default') === 'database';
        $queueAllowed = $database === 'healthy' && $databaseQueue
            && $this->probe(fn (): bool => config('app.env') !== 'production'
                || app(ProductionQueueConfiguration::class)->violations() === []) === 'healthy';
        $otherDriver = config('app.env') !== 'production' && ! $databaseQueue;
        $workerAge = $this->signals->threshold('worker_max_age_seconds', 180, 60, 3600);

        return [
            'database' => $database,
            'cache' => $cache,
            'private_storage' => $storage,
            'disk_capacity' => $capacity,
            'queue_default' => $queueAllowed ? $this->queue('default') : ($otherDriver ? 'not_applicable' : 'unavailable'),
            'queue_report_exports' => $queueAllowed ? $this->queue('report-exports') : ($otherDriver ? 'not_applicable' : 'unavailable'),
            'failed_jobs' => $queueAllowed ? $this->measure(fn (): string => $this->failedJobs()) : ($otherDriver ? 'not_applicable' : 'unavailable'),
            'worker_default' => $databaseQueue ? $this->signals->freshness('worker_default', $workerAge) : ($otherDriver ? 'not_applicable' : 'unavailable'),
            'worker_report_exports' => $databaseQueue ? $this->signals->freshness('worker_report_exports', $workerAge) : ($otherDriver ? 'not_applicable' : 'unavailable'),
            'scheduler' => $this->signals->freshness('scheduler', $this->signals->threshold('scheduler_max_age_seconds', 180, 60, 3600)),
            'backup' => config('operations.expect_backup') === true
                ? $this->signals->freshness('backup', $this->signals->threshold('backup_max_age_seconds', 86400, 60, 604800))
                : 'not_applicable',
        ];
    }

    private function cacheProbe(): bool
    {
        if (! $this->signals->cacheAllowed()) {
            return false;
        }

        $key = 'operations:v1:probe:'.Str::random(32);
        $value = Str::random(32);

        if (! Cache::add($key, $value, 60)) {
            return false;
        }

        try {
            return Cache::get($key) === $value;
        } finally {
            Cache::forget($key);
        }
    }

    private function queue(string $queue): string
    {
        return $this->measure(function () use ($queue): string {
            // The monitoring profile intentionally supports the existing fixed database queue tables.
            if (config('queue.connections.database.driver') !== 'database'
                || config('queue.connections.database.table') !== 'jobs'
                || ! in_array(config('queue.connections.database.connection'), [null, config('database.default')], true)) {
                return 'unavailable';
            }

            $now = now()->timestamp;
            $threshold = $this->signals->threshold('queue_backlog_threshold', 100, 1, 1000);
            $wait = $this->signals->threshold('queue_wait_seconds', 300, 10, 86400);
            $retry = config('queue.connections.database.retry_after');

            if (! is_int($retry) || $retry < 1 || $retry > 86400) {
                return 'unavailable';
            }

            $pending = DB::table('jobs')->where('queue', $queue)->whereNull('reserved_at')->where('available_at', '<=', $now);

            $backlog = (clone $pending)->limit($threshold)->get(['id'])->count() >= $threshold;
            $waiting = (clone $pending)->where('available_at', '<=', $now - $wait)->exists();
            $stale = DB::table('jobs')->where('queue', $queue)->where('reserved_at', '<=', $now - $retry)->exists();

            return $backlog || $waiting || $stale ? 'degraded' : 'healthy';
        });
    }

    private function failedJobs(): string
    {
        if (config('queue.failed.driver') !== 'database-uuids'
            || config('queue.failed.table') !== 'failed_jobs'
            || config('queue.failed.database') !== config('database.default')) {
            return 'unavailable';
        }

        return DB::table('failed_jobs')->exists() ? 'degraded' : 'healthy';
    }

    private function probe(callable $check): string
    {
        return $this->measure(fn (): string => $check() ? 'healthy' : 'unavailable');
    }

    private function measure(callable $check): string
    {
        try {
            return $check();
        } catch (Throwable) {
            return 'unavailable';
        }
    }
}
