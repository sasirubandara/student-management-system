<?php

return [
    'enabled' => env('OPERATIONS_MONITORING_ENABLED', false),
    'slow_request_ms' => env('OPERATIONS_SLOW_REQUEST_MS', 1000),
    'slow_query_ms' => env('OPERATIONS_SLOW_QUERY_MS', 500),
    'queue_backlog_threshold' => env('OPERATIONS_QUEUE_BACKLOG_THRESHOLD', 100),
    'queue_wait_seconds' => env('OPERATIONS_QUEUE_WAIT_SECONDS', 300),
    'worker_max_age_seconds' => env('OPERATIONS_WORKER_MAX_AGE_SECONDS', 180),
    'scheduler_max_age_seconds' => env('OPERATIONS_SCHEDULER_MAX_AGE_SECONDS', 180),
    'snapshot_max_age_seconds' => env('OPERATIONS_SNAPSHOT_MAX_AGE_SECONDS', 180),
    'minimum_disk_mb' => env('OPERATIONS_MINIMUM_DISK_MB', 512),
    'expect_backup' => env('OPERATIONS_EXPECT_BACKUP', false),
    'backup_max_age_seconds' => env('OPERATIONS_BACKUP_MAX_AGE_SECONDS', 86400),
];
