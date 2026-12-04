<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$app = require dirname(__DIR__, 3).'/bootstrap/app.php';

$app->make(Kernel::class)->bootstrap();

function reject(string $message): never
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

try {
    $phase = $argv[1] ?? '';

    if (! in_array($phase, ['preflight', 'postmigration'], true)) {
        reject('Expected preflight or postmigration.');
    }

    if (
        PHP_OS_FAMILY !== 'Linux'
        || getenv('CI') !== 'true'
        || getenv('RUN_MYSQL_SCHEDULING_INTEGRATION') !== '1'
        || config('app.env') !== 'testing'
    ) {
        reject('Dedicated Linux CI environment required.');
    }

    if (config('database.default') !== 'mysql') {
        reject('MySQL must be the default connection.');
    }

    $config = config('database.connections.mysql');

    if (
        ($config['driver'] ?? null) !== 'mysql'
        || ($config['host'] ?? null) !== '127.0.0.1'
        || (int) ($config['port'] ?? 0) !== 3306
        || ($config['database'] ?? null) !== 'scheduling_integration_ci'
        || ($config['username'] ?? null) !== 'scheduling_ci'
        || ! empty($config['url'])
        || ! empty($config['unix_socket'])
    ) {
        reject('Unexpected MySQL connection configuration.');
    }

    $connection = DB::connection('mysql');

    $identity = $connection->selectOne(
        'SELECT DATABASE() AS database_name, @@version AS version'
    );

    if (
        $identity === null
        || $identity->database_name !== 'scheduling_integration_ci'
    ) {
        reject('Connected to an unexpected database.');
    }

    if (! str_contains(strtolower($identity->version), '8.0.')) {
        reject('Expected MySQL 8.0 server.');
    }

    echo "PASS: Isolated MySQL connection verified.\n";
    echo "MySQL version: {$identity->version}\n";

    if ($phase === 'postmigration') {
        $requiredTables = [
            'academic_calendar_locks',
            'timetable_locks',
            'timetable_entries',
            'examinations',
        ];

        $tables = $connection->select(
            'SELECT TABLE_NAME, ENGINE
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
               AND TABLE_NAME IN (?, ?, ?, ?)',
            ['scheduling_integration_ci', ...$requiredTables]
        );

        $engines = [];

        foreach ($tables as $table) {
            $engines[$table->TABLE_NAME] = $table->ENGINE;
        }

        foreach ($requiredTables as $name) {
            if (($engines[$name] ?? null) !== 'InnoDB') {
                reject("Missing InnoDB table: {$name}");
            }
        }

        foreach (['academic_calendar_locks', 'timetable_locks'] as $name) {
            $exists = $connection->table($name)
                ->where('id', 1)
                ->exists();

            if (! $exists) {
                reject("Missing scheduling lock row: {$name}");
            }
        }

        echo "PASS: InnoDB tables and scheduling lock rows verified.\n";
    }
} catch (Throwable $exception) {
    reject(
        'Database verification failed: '
        .get_class($exception)
    );
}
