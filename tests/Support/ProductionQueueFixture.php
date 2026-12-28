<?php

namespace Tests\Support;

class ProductionQueueFixture
{
    public static function configuration(): array
    {
        return [
            'queue.default' => 'database',
            'queue.connections.database' => [
                'driver' => 'database',
                'connection' => null,
                'table' => 'jobs',
                'queue' => 'default',
                'retry_after' => 90,
                'after_commit' => true,
            ],
            'queue.batching' => [
                'database' => 'mysql',
                'table' => 'job_batches',
            ],
            'queue.failed' => [
                'driver' => 'database-uuids',
                'database' => 'mysql',
                'table' => 'failed_jobs',
            ],
        ];
    }
}
