<?php

use App\Services\BackupCaptureException;
use App\Services\BackupConfiguration;
use App\Services\BackupMysqlCapture;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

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

/**
 * Restore only the trusted dump emitted by the current isolated capture to
 * an empty disposable schema with a separate target-only fixture account.
 */
function restoreBackupFixture(string $path, string $root): void
{
    $password = getenv('BACKUP_RESTORE_FIXTURE_PASSWORD');

    if (getenv('CI') !== 'true' || getenv('RUN_MYSQL_BACKUP_INTEGRATION') !== '1'
        || config('app.env') !== 'testing' || $password !== 'synthetic_restore_test_password'
        || dirname(dirname($path)) !== $root || basename($path) !== 'snapshot.sql'
        || ! is_file($path) || is_link($path) || (fileperms($path) & 0777) !== 0600
        || ! is_executable('/usr/bin/mysql')) {
        throw new RuntimeException('Isolated MySQL restore fixture was rejected.');
    }

    $connection = new PDO(
        'mysql:host=127.0.0.1;port=3306;dbname=backup_restore_ci;charset=utf8mb4',
        'backup_restore_ci',
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
    );

    verifyBackupFixture($connection->query('SELECT DATABASE()')->fetchColumn() === 'backup_restore_ci'
        && (int) $connection->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn() === 0,
        'Restore target has the explicit disposable identity and is empty.');

    $credentials = $root.'/restore-client-'.bin2hex(random_bytes(16)).'.cnf';
    $mask = umask(0077);

    try {
        $options = fopen($credentials, 'x+b');
    } finally {
        umask($mask);
    }

    if (! is_resource($options)) {
        throw new RuntimeException('Isolated MySQL restore options could not be reserved.');
    }

    $input = null;
    $process = null;

    try {
        $contents = "[client]\nuser=backup_restore_ci\npassword=\"".$password."\"\nhost=127.0.0.1\nport=3306\nprotocol=TCP\nssl-mode=DISABLED\n";
        verifyBackupFixture(fwrite($options, $contents) === strlen($contents) && fflush($options)
            && (fileperms($credentials) & 0777) === 0600, 'Restore credentials use owner-only options.');
        fclose($options);
        $options = null;
        $input = fopen($path, 'rb');

        if (! is_resource($input)) {
            throw new RuntimeException('Isolated MySQL restore input could not be opened.');
        }

        $environment = array_fill_keys(array_keys(array_merge($_SERVER, $_ENV, getenv())), false);
        $environment['HOME'] = dirname($path);
        $environment['PATH'] = '/usr/bin:/bin';
        $environment['LC_ALL'] = 'C';
        $environment['MYSQL_TEST_LOGIN_FILE'] = dirname($path).'/.mylogin.cnf';

        $process = new Process([
            '/usr/bin/mysql',
            '--defaults-file='.$credentials,
            '--binary-mode',
            '--local-infile=0',
            '--skip-reconnect',
            '--database=backup_restore_ci',
        ], dirname($path), $environment, $input, 30);
        $process->disableOutput();

        verifyBackupFixture($process->run() === 0, 'Trusted synthetic SQL restored to the separate database.');
    } finally {
        try {
            if ($process !== null && $process->isRunning()) {
                $process->stop(0.0);
            }
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }

            if (is_resource($options)) {
                fclose($options);
            }

            if (! unlink($credentials)) {
                throw new RuntimeException('Isolated restore credential cleanup failed.');
            }
        }
    }

    verifyBackupFixture($connection->query('SELECT label FROM backup_fixture_parents WHERE id = 1')->fetchColumn() === 'synthetic-mysql-backup-marker'
        && $connection->query('SELECT HEX(payload) FROM backup_fixture_children WHERE parent_id = 1')->fetchColumn() === '0011FF',
        'Restored parent-child history and binary data match the source fixture.');

    try {
        $connection->exec('INSERT INTO backup_fixture_children VALUES (9, 999, NULL)');

        throw new RuntimeException('Restored target accepted an invalid foreign key.');
    } catch (PDOException $exception) {
        verifyBackupFixture($exception->getCode() === '23000', 'Restored target enforces foreign keys.');
    }

    try {
        $connection->query('SELECT COUNT(*) FROM backup_integration_ci.backup_fixture_parents');

        throw new RuntimeException('Restore account was able to read the source schema.');
    } catch (PDOException) {
        verifyBackupFixture(true, 'Restore account cannot access the source schema.');
    }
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

        restoreBackupFixture($path, $root);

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
