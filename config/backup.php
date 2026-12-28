<?php

return [
    // Backup execution and scheduling require separate explicit opt-in.
    'enabled' => env('BACKUP_ENABLED', false),
    'schedule_enabled' => env('BACKUP_SCHEDULE_ENABLED', false),
    'fixture_schedule_enabled' => env('BACKUP_FIXTURE_SCHEDULE_ENABLED', false),

    // The configured default connection must be explicitly selected.
    'source_connection' => env('BACKUP_SOURCE_CONNECTION'),

    // A pre-existing owner-only directory outside the application/source tree.
    'root' => env('BACKUP_ROOT'),

    // Dedicated key, never the application encryption key.
    'encryption_key' => env('BACKUP_ENCRYPTION_KEY'),

    'timeout_seconds' => env('BACKUP_TIMEOUT_SECONDS', 300),
    'max_bytes' => env('BACKUP_MAX_BYTES', 104857600),
];
