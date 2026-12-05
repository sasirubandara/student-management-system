<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 4).'/vendor/autoload.php';

$app = require dirname(__DIR__, 4).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function failTest(string $message): never
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function marker(string $name): string
{
    $directory = getenv('MYSQL_LOCK_TEST_DIR');

    if (! is_string($directory) || $directory === '') {
        failTest('Missing test directory.');
    }

    return $directory.'/'.$name;
}

function signalTest(string $name, string $value = 'ready'): void
{
    if (file_put_contents(marker($name), $value) === false) {
        failTest("Cannot write marker {$name}.");
    }
}

function awaitMarker(string $name): void
{
    $deadline = microtime(true) + 15;

    while (! is_file(marker($name))) {
        if (microtime(true) >= $deadline) {
            failTest("Timed out waiting for {$name}.");
        }

        usleep(50_000);
    }
}

try {
    $role = $argv[1] ?? '';

    if (! in_array($role, ['holder', 'contender'], true)) {
        failTest('Invalid worker role.');
    }

    $directory = realpath(getenv('MYSQL_LOCK_TEST_DIR') ?: '');
    $runner = realpath(getenv('RUNNER_TEMP') ?: '');

    if (
        PHP_OS_FAMILY !== 'Linux'
        || getenv('CI') !== 'true'
        || getenv('RUN_MYSQL_SCHEDULING_INTEGRATION') !== '1'
        || config('app.env') !== 'testing'
        || config('database.default') !== 'mysql'
        || ! is_string($directory)
        || ! is_string($runner)
        || ! str_starts_with($directory, $runner.'/')
    ) {
        failTest('Unsafe integration environment.');
    }

    $config = config('database.connections.mysql');

    if (
        ($config['host'] ?? null) !== '127.0.0.1'
        || (int) ($config['port'] ?? 0) !== 3306
        || ($config['database'] ?? null) !== 'scheduling_integration_ci'
        || ($config['username'] ?? null) !== 'scheduling_ci'
        || ! empty($config['url'])
        || ! empty($config['unix_socket'])
    ) {
        failTest('Unexpected MySQL configuration.');
    }

    $connection = DB::connection('mysql');

    $identity = $connection->selectOne(
        'SELECT DATABASE() AS database_name,
                CONNECTION_ID() AS connection_id'
    );

    if ($identity->database_name !== 'scheduling_integration_ci') {
        failTest('Unexpected connected database.');
    }

    signalTest(
        $role.'-connection',
        (string) $identity->connection_id
    );

    if ($role === 'holder') {
        $connection->transaction(function () use ($connection): void {
            $row = $connection->selectOne(
                'SELECT id FROM timetable_locks
                 WHERE id = 1 FOR UPDATE'
            );

            if ($row === null) {
                failTest('Lock row not found.');
            }

            signalTest('holder-acquired');

            awaitMarker('release-holder');
        });

        signalTest('holder-released');

        echo "PASS: Holder released the InnoDB row lock.\n";

        exit(0);
    }

    awaitMarker('holder-acquired');

    $blocked = false;

    try {
        $connection->transaction(function () use ($connection): void {
            $connection->selectOne(
                'SELECT id FROM timetable_locks
                 WHERE id = 1 FOR UPDATE NOWAIT'
            );
        });
    } catch (QueryException $exception) {
        // MySQL 8 error 3572: lock could not be acquired NOWAIT.
        $blocked = (int) ($exception->errorInfo[1] ?? 0) === 3572;

        if (! $blocked) {
            throw $exception;
        }
    }

    if (! $blocked) {
        failTest('Contender unexpectedly acquired the held lock.');
    }

    signalTest('contention-confirmed');

    // Once the holder commits, a normal locking read must succeed.
    $connection->transaction(function () use ($connection): void {
        $row = $connection->selectOne(
            'SELECT id FROM timetable_locks
             WHERE id = 1 FOR UPDATE'
        );

        if ($row === null) {
            failTest('Lock row disappeared.');
        }
    });

    signalTest('contender-acquired');

    echo "PASS: Contender acquired lock after release.\n";
} catch (Throwable $exception) {
    failTest(get_class($exception).': '.$exception->getMessage());
}
