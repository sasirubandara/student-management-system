<?php

use App\Services\BackupCaptureException;
use App\Services\BackupConfiguration;
use App\Services\BackupMysqlCapture;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Laravel's CLI exception handler can render an unhandled exception without
// setting a failing process exit code. This standalone CI harness must fail.
set_exception_handler(static function (Throwable $exception): void {
    $message = $exception instanceof BackupCaptureException && preg_match('/\AIsolated MySQL snapshot capture failed: (?:fixture-preflight|private-stage|client-setup|client-execution|client-exit|output-write|output-verification|consumer)\.\z/', $exception->getMessage()) === 1
        ? $exception->getMessage()
        : 'Isolated MySQL capture fixture failed.';
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
});

function verifyBackupFixture(bool $condition, string $label): void
{
    if (! $condition) {
        throw new RuntimeException($label);
    }

    echo 'PASS: '.$label.PHP_EOL;
}

if (getenv('CI') !== 'true' || getenv('RUN_MYSQL_BACKUP_INTEGRATION') !== '1'
    || config('app.env') !== 'testing'
    || config('database.default') !== 'mysql'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || config('database.connections.mysql.database') !== 'backup_integration_ci') {
    exit(1);
}

if (! class_exists(BackupMysqlCapture::class)) {
    fwrite(STDERR, 'MySQL capture service is not implemented.'.PHP_EOL);
    exit(1);
}

$root = realpath(sys_get_temp_dir()).'/sms-mysql-backup-'.bin2hex(random_bytes(16));
mkdir($root, 0700);

config([
    'backup.enabled' => true,
    'backup.schedule_enabled' => false,
    'backup.source_connection' => 'mysql',
    'backup.root' => $root,
    'backup.encryption_key' => 'base64:'.base64_encode(str_repeat('b', 32)),
    'backup.timeout_seconds' => 30,
    'backup.max_bytes' => 1048576,
]);

try {
    DB::statement('CREATE TABLE backup_fixture_parents (id BIGINT PRIMARY KEY, label VARCHAR(100) NOT NULL) ENGINE=InnoDB');
    DB::statement('CREATE TABLE backup_fixture_children (id BIGINT PRIMARY KEY, parent_id BIGINT NOT NULL, payload LONGBLOB, FOREIGN KEY (parent_id) REFERENCES backup_fixture_parents(id)) ENGINE=InnoDB');
    DB::table('backup_fixture_parents')->insert(['id' => 1, 'label' => 'synthetic-mysql-backup-marker']);
    DB::table('backup_fixture_children')->insert(['id' => 1, 'parent_id' => 1, 'payload' => hex2bin('0011ff')]);

    verifyBackupFixture(app(BackupConfiguration::class)->violations() === [], 'Fixture backup configuration preflight passed.');
    echo 'Fixture schema and committed synthetic data prepared.'.PHP_EOL;
    $observed = null;
    $contents = app(BackupMysqlCapture::class)->withSnapshot(function (string $path) use ($root, &$observed): string {
        $observed = $path;
        verifyBackupFixture(str_starts_with($path, $root.'/'), 'Capture uses the isolated private root.');
        verifyBackupFixture((fileperms($path) & 0777) === 0600, 'Temporary dump is owner-only.');
        verifyBackupFixture((fileperms(dirname($path)) & 0777) === 0700, 'Temporary directory is owner-only.');

        verifyBackupFixture(scandir(dirname($path)) === ['.', '..', 'snapshot.sql'], 'Credential configuration is removed before consumer invocation.');

        return file_get_contents($path);
    });

    verifyBackupFixture(str_contains($contents, 'CREATE TABLE') && str_contains($contents, 'backup_fixture_parents')
        && str_contains($contents, 'synthetic-mysql-backup-marker'), 'Dump contains schema and synthetic committed data.');
    verifyBackupFixture(! str_contains($contents, config('database.connections.mysql.password')), 'Dump excludes source credentials.');
    verifyBackupFixture(preg_match('/^\s*(?:CREATE DATABASE|USE\s|DROP TABLE)/mi', $contents) === 0, 'Dump does not select, create or drop a database or existing table.');
    verifyBackupFixture(! is_file($observed) && scandir($root) === ['.', '..'], 'Managed temporary dump removed.');
    verifyBackupFixture(DB::table('backup_fixture_children')->count() === 1, 'Source data remains unchanged.');

    $called = false;

    try {
        app(BackupMysqlCapture::class)->withSnapshot(function (string $path) use (&$called): void {
            $called = true;

            throw new RuntimeException('Confidential fixture consumer diagnostic: '.$path);
        });

        throw new RuntimeException('Consumer failure was accepted.');
    } catch (BackupCaptureException $exception) {
        verifyBackupFixture($called && ! str_contains($exception->getMessage(), 'Confidential fixture')
            && $exception->getPrevious() === null && scandir($root) === ['.', '..'], 'Consumer failure is isolated and temporary files are removed.');
    }

    config(['database.connections.mysql.database' => 'unexpected_fixture']);

    try {
        $called = false;

        try {
            app(BackupMysqlCapture::class)->withSnapshot(function () use (&$called): void {
                $called = true;
            });

            throw new RuntimeException('Unexpected source identity was accepted.');
        } catch (BackupCaptureException $exception) {
            verifyBackupFixture(! $called && $exception->getPrevious() === null
                && scandir($root) === ['.', '..'], 'Unexpected source identity rejected before staging.');
        }
    } finally {
        config(['database.connections.mysql.database' => 'backup_integration_ci']);
    }

    DB::statement('CREATE TABLE backup_fixture_nontransactional (id INT PRIMARY KEY) ENGINE=MyISAM');

    try {
        $called = false;

        try {
            app(BackupMysqlCapture::class)->withSnapshot(function () use (&$called): void {
                $called = true;
            });

            throw new RuntimeException('Nontransactional schema was accepted.');
        } catch (BackupCaptureException $exception) {
            verifyBackupFixture(! $called && ! str_contains($exception->getMessage(), $root)
                && $exception->getPrevious() === null, 'Nontransactional schema rejected confidentially.');
        }
    } finally {
        DB::statement('DROP TABLE backup_fixture_nontransactional');
    }

    DB::statement('INSERT INTO backup_fixture_children VALUES (2, 1, REPEAT(?, 2097152))', ['x']);
    $called = false;

    try {
        app(BackupMysqlCapture::class)->withSnapshot(function () use (&$called): void {
            $called = true;
        });

        throw new RuntimeException('Oversized dump was accepted.');
    } catch (BackupCaptureException $exception) {
        verifyBackupFixture(! $called && $exception->getPrevious() === null, 'Oversized dump rejected without invoking consumer.');
    }

    verifyBackupFixture(scandir($root) === ['.', '..'], 'No partial dump or credential stage remains.');
    verifyBackupFixture(DB::table('backup_fixture_children')->count() === 2, 'Rejected capture did not change source data.');
} finally {
    File::deleteDirectory($root);
}
