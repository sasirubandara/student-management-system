<?php

namespace App\Services\Operations;

use App\Services\ProductionCacheConfiguration;
use App\Services\ProductionDatabaseConfiguration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class OperationalSignals
{
    public const CHECKS = [
        'database', 'cache', 'private_storage', 'disk_capacity',
        'queue_default', 'queue_report_exports', 'failed_jobs',
        'worker_default', 'worker_report_exports', 'scheduler', 'backup',
    ];

    public const STATES = ['healthy', 'degraded', 'unavailable', 'not_applicable'];

    private const PREFIX = 'operations:v1:';

    private const HEARTBEATS = ['worker_default', 'worker_report_exports', 'scheduler', 'backup'];

    private array $last = [];

    private bool $writing = false;

    public function enabled(): bool
    {
        return config('operations.enabled') === true;
    }

    public function threshold(string $name, int $default, int $min, int $max): int
    {
        $value = config('operations.'.$name);

        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,8}\z/', $value) === 1) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= $min && $value <= $max ? $value : $default;
    }

    public function cacheAllowed(): bool
    {
        return config('app.env') !== 'production'
            || (app(ProductionDatabaseConfiguration::class)->violations() === []
                && app(ProductionCacheConfiguration::class)->violations() === []);
    }

    public function recordWorker(mixed $connection, mixed $queue): void
    {
        if ($connection !== 'database') {
            return;
        }

        $signal = match ($queue) {
            'default' => 'worker_default',
            'report-exports' => 'worker_report_exports',
            default => null,
        };

        if ($signal !== null && $this->enabled() && $this->allowLocal($signal, 30)) {
            $this->record($signal);
        }
    }

    public function record(string $signal): bool
    {
        if (! $this->enabled() || ! in_array($signal, self::HEARTBEATS, true)) {
            return false;
        }

        try {
            return $this->cacheAllowed()
                && Cache::put(self::PREFIX.$signal, now()->timestamp, 604800);
        } catch (Throwable) {
            return false;
        }
    }

    public function freshness(string $signal, int $maxAge): string
    {
        if (! in_array($signal, self::HEARTBEATS, true)) {
            return 'unavailable';
        }

        try {
            if (! $this->cacheAllowed()) {
                return 'unavailable';
            }

            $time = Cache::get(self::PREFIX.$signal);

            return $this->fresh($time, $maxAge) ? 'healthy' : 'degraded';
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    public function publish(array $checks): bool
    {
        if (! $this->enabled() || ! $this->validChecks($checks)) {
            return false;
        }

        try {
            return $this->cacheAllowed() && Cache::put(self::PREFIX.'snapshot', [
                'checked_at' => now()->timestamp,
                'checks' => $checks,
            ], 3600);
        } catch (Throwable) {
            return false;
        }
    }

    public function snapshot(): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        try {
            if (! $this->cacheAllowed()) {
                return null;
            }

            $snapshot = Cache::get(self::PREFIX.'snapshot');

            if (! is_array($snapshot)
                || ! $this->fresh($snapshot['checked_at'] ?? null, $this->threshold('snapshot_max_age_seconds', 180, 30, 3600))
                || ! is_array($snapshot['checks'] ?? null)
                || ! $this->validChecks($snapshot['checks'])) {
                return null;
            }

            return [
                'checked_at' => $snapshot['checked_at'],
                'checks' => $snapshot['checks'],
            ];
        } catch (Throwable) {
            return null;
        }
    }

    public function healthy(array $checks): bool
    {
        return $this->validChecks($checks)
            && array_diff($checks, ['healthy', 'not_applicable']) === [];
    }

    public function alert(array $checks): void
    {
        if (! $this->enabled() || ! $this->validChecks($checks)) {
            return;
        }

        foreach ($checks as $check => $state) {
            if (in_array($state, ['healthy', 'not_applicable'], true)) {
                continue;
            }

            // An unavailable shared cache must not hide an unhealthy check.
            // In that case the external polling interval bounds alert volume.
            try {
                if ($this->cacheAllowed() && ! Cache::add(self::PREFIX.'alert:'.$check, true, 300)) {
                    continue;
                }
            } catch (Throwable) {
                // Fall back to one fixed alert per check per invocation.
            }

            $this->emit('Operational health check requires attention.', ['check' => $check, 'state' => $state]);
        }
    }

    public function slow(string $signal, float $milliseconds): void
    {
        if (! $this->enabled() || ! in_array($signal, ['request', 'query'], true)
            || ! is_finite($milliseconds) || $milliseconds < 0) {
            return;
        }

        $threshold = $signal === 'request'
            ? $this->threshold('slow_request_ms', 1000, 10, 60000)
            : $this->threshold('slow_query_ms', 500, 10, 60000);

        if ($milliseconds >= $threshold && $this->allowLocal($signal, 60)) {
            $this->emit('Operational slow execution detected.', [
                'signal' => $signal,
                'duration_ms' => (int) min(3600000, ceil($milliseconds)),
            ]);
        }
    }

    private function emit(string $message, array $context): void
    {
        if ($this->writing) {
            return;
        }

        $this->writing = true;

        try {
            Log::warning($message, $context);
        } catch (Throwable) {
            // Monitoring must never replace the original application outcome.
        } finally {
            $this->writing = false;
        }
    }

    private function allowLocal(string $signal, int $seconds): bool
    {
        $now = hrtime(true);
        $previous = $this->last[$signal] ?? null;

        if ($previous !== null && $now - $previous < $seconds * 1000000000) {
            return false;
        }

        $this->last[$signal] = $now;

        return true;
    }

    private function fresh(mixed $time, int $maxAge): bool
    {
        $now = now()->timestamp;

        return is_int($time) && $time > 0 && $time <= $now && $now - $time <= $maxAge;
    }

    private function validChecks(array $checks): bool
    {
        if (array_keys($checks) !== self::CHECKS) {
            return false;
        }

        foreach ($checks as $state) {
            if (! in_array($state, self::STATES, true)) {
                return false;
            }
        }

        return true;
    }
}
