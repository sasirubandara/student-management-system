<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;

class ProductionQueueConfiguration
{
    private const WORKER_TIMEOUT = 60;

    private const WORKER_TRIES = 1;

    private const MIN_RETRY_AFTER = 90;

    private const MAX_RETRY_AFTER = 900;

    public function __construct(private readonly Repository $config) {}

    public function isProduction(): bool
    {
        return $this->config->get('app.env') === 'production';
    }

    /**
     * Validate the resolved queue profile without resolving or contacting a queue.
     *
     * @return array<string, string>
     */
    public function violations(): array
    {
        $violations = [];
        $connection = $this->config->get('queue.connections.database');

        if ($this->config->get('queue.default') !== 'database'
            || ! is_array($connection) || ($connection['driver'] ?? null) !== 'database') {
            $violations['QUEUE_CONNECTION'] = 'Use the verified persistent database queue connection.';
        }

        if (is_array($connection)) {
            if (! in_array($connection['connection'] ?? null, [null, 'mysql'], true)) {
                $violations['DB_QUEUE_CONNECTION'] = 'Use the validated default MySQL connection.';
            }

            if (($connection['table'] ?? null) !== 'jobs') {
                $violations['DB_QUEUE_TABLE'] = 'Use the migrated jobs table.';
            }

            if (($connection['queue'] ?? null) !== 'default') {
                $violations['DB_QUEUE'] = 'Keep the application default queue name.';
            }

            if (! $this->validRetryAfter($connection['retry_after'] ?? null)) {
                $violations['DB_QUEUE_RETRY_AFTER'] = 'Use a canonical whole-second reservation lease between 90 and 900 seconds.';
            }

            if (($connection['after_commit'] ?? null) !== true) {
                $violations['DB_QUEUE_AFTER_COMMIT'] = 'Enable dispatch after successful database commit.';
            }
        }

        if ($this->config->get('queue.failed.driver') !== 'database-uuids') {
            $violations['QUEUE_FAILED_DRIVER'] = 'Use persistent UUID-based database failed-job storage.';
        }

        if ($this->config->get('queue.failed.database') !== 'mysql') {
            $violations['QUEUE_FAILED_DATABASE'] = 'Use the validated MySQL database for failed jobs.';
        }

        if ($this->config->get('queue.failed.table') !== 'failed_jobs') {
            $violations['QUEUE_FAILED_TABLE'] = 'Use the migrated failed_jobs table.';
        }

        if ($this->config->get('queue.batching.database') !== 'mysql') {
            $violations['QUEUE_BATCH_DATABASE'] = 'Use the validated MySQL database for job batches.';
        }

        if ($this->config->get('queue.batching.table') !== 'job_batches') {
            $violations['QUEUE_BATCH_TABLE'] = 'Use the migrated job_batches table.';
        }

        return $violations;
    }

    /**
     * Check the native worker's raw options before Laravel interprets them.
     *
     * @return array<string, string>
     */
    public function workerViolations(mixed $connection, mixed $queue, mixed $timeout, mixed $tries): array
    {
        $violations = $this->violations();

        if (($connection ?? $this->config->get('queue.default')) !== 'database') {
            $violations['QUEUE_WORKER_CONNECTION'] = 'Run workers on the verified database queue connection.';
        }

        if (! in_array($queue ?? $this->config->get('queue.connections.database.queue'), ['default', 'report-exports'], true)) {
            $violations['QUEUE_WORKER_QUEUE'] = 'Run a worker for one approved application queue.';
        }

        if (! in_array($timeout, [self::WORKER_TIMEOUT, (string) self::WORKER_TIMEOUT], true)) {
            $violations['QUEUE_WORKER_TIMEOUT'] = 'Use the verified 60-second worker timeout.';
        }

        if (! in_array($tries, [self::WORKER_TRIES, (string) self::WORKER_TRIES], true)) {
            $violations['QUEUE_WORKER_TRIES'] = 'Use one worker attempt per job.';
        }

        return $violations;
    }

    /**
     * Normalize canonical decimal strings without concealing malformed values.
     */
    public static function normalizeRetryAfter(mixed $value): mixed
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,2}\z/', $value) === 1
            ? (int) $value
            : $value;
    }

    private function validRetryAfter(mixed $value): bool
    {
        $value = self::normalizeRetryAfter($value);

        return is_int($value) && $value >= self::MIN_RETRY_AFTER && $value <= self::MAX_RETRY_AFTER;
    }
}
