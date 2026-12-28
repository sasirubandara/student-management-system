<?php

namespace App\Services;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Throwable;

class BackupMysqlCapture
{
    public function __construct(
        private readonly Repository $config,
        private readonly BackupConfiguration $configuration,
    ) {}

    /**
     * Isolated CI fixture only. No production data or persistent artifact.
     * The caller must consume the private snapshot synchronously.
     */
    public function withSnapshot(Closure $consumer): mixed
    {
        $phase = 'fixture-preflight';
        $stage = null;
        $stageIdentity = null;
        $stream = null;
        $process = null;

        try {
            $this->verifyFixture();
            $phase = 'private-stage';
            $root = $this->config->get('backup.root');
            $maximum = (int) $this->config->get('backup.max_bytes');
            $rootIdentity = $this->identity($root, 0040000, 0700);
            $directory = $root.'/capture-'.bin2hex(random_bytes(16));

            if (! @mkdir($directory, 0700)) {
                throw new BackupCaptureException('Private dump staging could not be created.');
            }

            $stage = $directory;
            $stageIdentity = $this->identity($stage, 0040000, 0700);
            $destination = $stage.'/snapshot.sql';
            $credentials = $stage.'/client.cnf';
            $stream = $this->reserve($destination);
            $destinationIdentity = $this->identity($destination, 0100000, 0600);
            $options = $this->reserve($credentials);

            try {
                $password = $this->config->get('database.connections.mysql.password');
                $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $password);
                $contents = "[client]\nuser=backup_ci\npassword=\"".$escaped."\"\n"
                    ."protocol=TCP\nhost=127.0.0.1\nport=3306\nssl-mode=DISABLED\n";

                if (@fwrite($options, $contents) !== strlen($contents) || ! @fflush($options)) {
                    throw new BackupCaptureException('Private client configuration could not be written.');
                }
            } finally {
                fclose($options);
            }

            $this->identity($credentials, 0100000, 0600);

            if ($this->identity($root, 0040000, 0700) !== $rootIdentity) {
                throw new BackupCaptureException('Backup root identity changed.');
            }

            // Fixed binary and options only. The first argument selects our
            // owner-only client option file. No raw password enters argv.
            $phase = 'client-setup';
            $binary = '/usr/bin/mysqldump';

            if (! is_file($binary) || ! is_executable($binary)) {
                throw new BackupCaptureException('Approved MySQL client is unavailable.');
            }

            $environment = array_fill_keys(array_keys(array_merge($_SERVER, $_ENV, getenv())), false);
            // MySQL 8.0 predates --no-login-paths. Use the documented
            // isolated login-file path as well as a fresh private HOME.
            $environment['HOME'] = $stage;
            $environment['MYSQL_TEST_LOGIN_FILE'] = $stage.'/.mylogin.cnf';
            $environment['PATH'] = '/usr/bin:/bin';
            $environment['LC_ALL'] = 'C';

            $process = new Process([
                $binary,
                '--defaults-file='.$credentials,
                '--single-transaction',
                '--quick',
                '--skip-lock-tables',
                '--no-tablespaces',
                '--set-gtid-purged=OFF',
                '--column-statistics=0',
                '--skip-triggers',
                '--hex-blob',
                '--skip-add-locks',
                '--skip-add-drop-table',
                '--skip-comments',
                '--skip-dump-date',
                '--default-character-set=utf8mb4',
                'backup_integration_ci',
            ], $stage, $environment);
            $process->setTimeout((int) $this->config->get('backup.timeout_seconds'));
            $process->disableOutput();
            $bytes = 0;
            $phase = 'client-execution';
            $exit = $process->run(function (string $type, string $chunk) use ($stream, $maximum, &$bytes): void {
                if ($type !== Process::OUT) {
                    return;
                }

                $length = strlen($chunk);

                if ($length > $maximum - $bytes || @fwrite($stream, $chunk) !== $length) {
                    throw new BackupCaptureException('Dump output exceeded a resource boundary.');
                }

                $bytes += $length;
            });

            $phase = $exit !== 0 ? 'client-exit' : 'output-write';

            if ($exit !== 0 || $bytes < 1 || ! @fflush($stream)) {
                throw new BackupCaptureException('MySQL snapshot could not be captured.');
            }

            fclose($stream);
            $stream = null;

            $phase = 'output-verification';

            if ($this->identity($root, 0040000, 0700) !== $rootIdentity
                || $this->identity($stage, 0040000, 0700) !== $stageIdentity
                || $this->identity($destination, 0100000, 0600) !== $destinationIdentity
                || @filesize($destination) !== $bytes || ! @unlink($credentials)) {
                throw new BackupCaptureException('MySQL capture output could not be verified.');
            }

            $phase = 'consumer';

            return $consumer($destination);
        } catch (Throwable) {
            // Process and database exceptions may contain connection
            // configuration, SQL, paths or data. Do not chain or log them.
            throw new BackupCaptureException('Isolated MySQL snapshot capture failed: '.$phase.'.');
        } finally {
            try {
                if ($process !== null && $process->isRunning()) {
                    $process->stop(0.0);
                }
            } catch (Throwable) {
                throw new BackupCaptureException('Isolated MySQL capture process cleanup failed.');
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }

                if ($stage !== null && ! $this->removeStage($stage, $stageIdentity)) {
                    throw new BackupCaptureException('Private MySQL capture cleanup could not be verified.');
                }
            }
        }
    }

    private function verifyFixture(): void
    {
        $connection = $this->config->get('database.connections.mysql');

        if (getenv('CI') !== 'true' || getenv('RUN_MYSQL_BACKUP_INTEGRATION') !== '1'
            || $this->config->get('app.env') !== 'testing'
            || ! $this->configuration->enabled()
            || $this->config->get('backup.source_connection') !== 'mysql'
            || $this->configuration->violations() !== []
            || ! is_array($connection) || ($connection['host'] ?? null) !== '127.0.0.1'
            || ($connection['database'] ?? null) !== 'backup_integration_ci'
            || ($connection['username'] ?? null) !== 'backup_ci'
            || (string) ($connection['port'] ?? '') !== '3306'
            || ! in_array($connection['unix_socket'] ?? null, [null, ''], true)
            || preg_match('/[\x00-\x1f\x7f]/', $connection['password']) !== 0) {
            throw new BackupCaptureException('Isolated MySQL capture configuration is not valid.');
        }

        $database = DB::connection('mysql');

        if ($database->selectOne('SELECT DATABASE() AS source_name')->source_name !== 'backup_integration_ci') {
            throw new BackupCaptureException('MySQL fixture identity is not valid.');
        }

        $tables = $database->select('SELECT TABLE_TYPE AS table_type, ENGINE AS table_engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');

        if ($tables === []) {
            throw new BackupCaptureException('MySQL fixture has no tables.');
        }

        foreach ($tables as $table) {
            if ($table->table_type !== 'BASE TABLE' || $table->table_engine !== 'InnoDB') {
                throw new BackupCaptureException('MySQL fixture contains an unsupported table.');
            }
        }

        foreach ([
            'SELECT COUNT(*) AS total FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()',
            'SELECT COUNT(*) AS total FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()',
            'SELECT COUNT(*) AS total FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()',
        ] as $query) {
            if ((int) $database->selectOne($query)->total !== 0) {
                throw new BackupCaptureException('MySQL fixture contains unsupported database objects.');
            }
        }
    }

    /** @return resource */
    private function reserve(string $path)
    {
        $mask = umask(0077);

        try {
            $stream = @fopen($path, 'x+b');
        } finally {
            umask($mask);
        }

        if (! is_resource($stream)) {
            throw new BackupCaptureException('Private MySQL capture file could not be reserved.');
        }

        return $stream;
    }

    private function identity(string $path, int $type, int $mode): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        if (! is_array($stat) || ($stat['mode'] & 0170000) !== $type
            || ($stat['mode'] & 07777) !== $mode || $stat['uid'] !== posix_geteuid()
            || @realpath($path) !== $path || ($type === 0100000 && $stat['nlink'] !== 1)) {
            throw new BackupCaptureException('MySQL capture path identity could not be verified.');
        }

        return [$stat['dev'], $stat['ino']];
    }

    private function removeStage(string $stage, ?array $identity): bool
    {
        try {
            if ($identity === null || $this->identity($stage, 0040000, 0700) !== $identity) {
                return false;
            }

            $entries = @scandir($stage);

            if (! is_array($entries)) {
                return false;
            }

            $entries = array_diff($entries, ['.', '..']);
            $managed = ['client.cnf', 'snapshot.sql'];
            $complete = array_diff($entries, $managed) === [];

            foreach (array_intersect($managed, $entries) as $entry) {
                if ($this->identity($stage, 0040000, 0700) !== $identity) {
                    return false;
                }

                if (! @unlink($stage.'/'.$entry)) {
                    $complete = false;
                }
            }

            return $complete && $this->identity($stage, 0040000, 0700) === $identity && @rmdir($stage);
        } catch (Throwable) {
            return false;
        }
    }
}
