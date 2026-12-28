<?php

namespace App\Services;

use App\Services\Documents\StudentDocumentPath;
use Closure;
use DirectoryIterator;
use Illuminate\Contracts\Config\Repository;
use SQLite3;
use Throwable;

/**
 * A deliberately isolated, synthetic SQLite recovery drill. No production
 * execution, web route, arbitrary restore destination or live schedule.
 */
class BackupRecoveryDrill
{
    private const MAX_DOCUMENTS = 128;

    private const MAX_SETS = 32;

    public function __construct(
        private readonly Repository $config,
        private readonly BackupConfiguration $configuration,
        private readonly BackupSqliteCapture $capture,
        private readonly BackupRecoveryArchive $archive,
    ) {}

    public function create(string $fixture): string
    {
        return $this->withLease($fixture, function (string $root, int $deadline) use ($fixture): string {
            $id = bin2hex(random_bytes(16));
            $stage = $this->stage($root);
            $partial = $stage.'/artifact';

            try {
                // Reserved transaction prevents competing SQLite writers while
                // the isolated fixture's document inventory is captured.
                $source = new SQLite3($fixture.'/source.sqlite', SQLITE3_OPEN_READWRITE);
                $source->enableExceptions(true);
                $source->busyTimeout(0);

                try {
                    $source->exec('BEGIN IMMEDIATE');

                    $this->capture->withSnapshot(function (string $database) use ($source, $fixture, $partial, $deadline, $id): void {
                        $entries = $this->inventory($database, $deadline);
                        $paths = [$database];
                        $metadata = [['kind' => 'database', 'path' => '', 'student_id' => 0]];
                        $observed = [];

                        foreach ($entries as $entry) {
                            $path = $this->document($fixture, $entry);
                            $observed[$path] = $this->fileIdentity($path, 0600);
                            $paths[] = $path;
                            $metadata[] = ['kind' => 'document', 'path' => $entry['path'], 'student_id' => $entry['student_id']];
                        }

                        $key = $this->key();

                        try {
                            $manifest = $this->archive->write($partial, $id, $paths, $metadata, $key, $this->maximum(), $deadline);
                            $this->require($this->archive->read($partial, null, $id, $key, $this->maximum(), $deadline) === $manifest);
                        } finally {
                            sodium_memzero($key);
                        }

                        foreach ($entries as $index => $entry) {
                            $path = $this->document($fixture, $entry);
                            $this->require($this->fileIdentity($path, 0600) === $observed[$path]
                                && $manifest[$index + 1]['size'] === $entry['size']
                                && $this->archive->digest($path, $this->maximum(), $deadline) === $manifest[$index + 1]['sha256']);
                        }

                        $this->require($entries === $this->readInventory($source, $deadline));
                    });
                } finally {
                    $source->close();
                }

                // Do not publish before the snapshot service has completed
                // its own plaintext cleanup and released the source lock.
                $this->checkTime($deadline);
                $target = $root.'/'.$id.'.smsbackup';
                $this->require(@lstat($target) === false && @rename($partial, $target));

                return $id;
            } finally {
                $this->cleanStage($stage, ['artifact']);
            }
        });
    }

    public function withRestored(string $fixture, string $id, Closure $consumer): mixed
    {
        return $this->withLease($fixture, fn (string $root, int $deadline): mixed => $this->restore($root, $id, $deadline, $consumer));
    }

    /** @return list<string> */
    public function retentionPreview(string $fixture, int $keep): array
    {
        return $this->withLease($fixture, fn (string $root, int $deadline): array => $this->retentionCandidates($root, $keep, $deadline));
    }

    /** @return list<string> */
    public function prune(string $fixture, int $keep, array $confirmed): array
    {
        return $this->withLease($fixture, function (string $root, int $deadline) use ($keep, $confirmed): array {
            $candidates = $this->retentionCandidates($root, $keep, $deadline);
            $this->require($confirmed === $candidates);

            foreach ($candidates as $id) {
                $this->checkTime($deadline);
                $path = $root.'/'.$id.'.smsbackup';
                $this->fileIdentity($path, 0600);
                $this->require(@unlink($path));
            }

            return $candidates;
        });
    }

    private function withLease(string $fixture, Closure $operation): mixed
    {
        $lease = null;

        try {
            $root = $this->guard($fixture);
            $deadline = hrtime(true) + (int) $this->config->get('backup.timeout_seconds') * 1000000000;
            $lock = $root.'/.recovery.lock';
            $mask = umask(0077);

            try {
                $lease = @fopen($lock, 'x+b');

                if ($lease === false) {
                    $this->fileIdentity($lock, 0600);
                    $lease = @fopen($lock, 'r+b');
                }
            } finally {
                umask($mask);
            }

            $this->require(is_resource($lease));
            $this->require($this->fileIdentity($lock, 0600) === $this->identity(@fstat($lease)));
            $this->require(@flock($lease, LOCK_EX | LOCK_NB));

            try {
                $this->require($root === $this->guard($fixture));

                return $operation($root, $deadline);
            } finally {
                @flock($lease, LOCK_UN);
            }
        } catch (Throwable) {
            // Fixed diagnostic only. Never retain source SQL, paths, secrets,
            // student records, process output or consumer exceptions.
            throw new BackupCaptureException('Isolated recovery operation failed.');
        } finally {
            if (is_resource($lease)) {
                @fclose($lease);
            }
        }
    }

    private function guard(string $fixture): string
    {
        $this->require(PHP_SAPI === 'cli' && $this->config->get('app.env') === 'testing'
            && $this->configuration->enabled()
            && $this->config->get('backup.source_connection') === 'sqlite'
            && $this->configuration->violations() === []
            && function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push'));
        $temporary = realpath(sys_get_temp_dir());
        $this->require(is_string($temporary) && dirname($fixture) === $temporary
            && preg_match('/\Asms-recovery-fixture-[0-9a-f]{32}\z/', basename($fixture)) === 1);
        $this->directory($fixture);
        $root = $fixture.'/backups';
        $this->directory($root);
        $this->directory($fixture.'/documents');
        $disk = $this->config->get('filesystems.disks.student_documents');

        $this->require($root === $this->config->get('backup.root')
            && $fixture.'/source.sqlite' === $this->config->get('database.connections.sqlite.database')
            && is_array($disk) && ($disk['driver'] ?? null) === 'local'
            && ($disk['root'] ?? null) === $fixture.'/documents'
            && ($disk['visibility'] ?? null) === 'private'
            && ($disk['serve'] ?? null) === false);
        $this->fileIdentity($fixture.'/source.sqlite', 0600);

        return $root;
    }

    private function restore(string $root, string $id, int $deadline, Closure $consumer): mixed
    {
        $this->require(preg_match('/\A[0-9a-f]{32}\z/', $id) === 1);
        $path = $root.'/'.$id.'.smsbackup';
        $before = $this->fileIdentity($path, 0600);
        $stage = $this->stage($root);
        $managed = array_merge(['database.sqlite', 'database.sqlite-wal', 'database.sqlite-shm', 'database.sqlite-journal'], array_map(static fn (int $index): string => 'document-'.$index, range(1, self::MAX_DOCUMENTS)));

        try {
            $key = $this->key();

            try {
                $entries = $this->archive->read($path, $stage, $id, $key, $this->maximum(), $deadline);
            } finally {
                sodium_memzero($key);
            }

            $database = $stage.'/database.sqlite';
            $inventory = $this->inventory($database, $deadline);
            $this->require(count($entries) === count($inventory) + 1);
            $documents = [];

            foreach ($inventory as $index => $entry) {
                $manifest = $entries[$index + 1];
                $this->require($manifest['kind'] === 'document'
                    && $entry['path'] === $manifest['path']
                    && $entry['student_id'] === $manifest['student_id']
                    && $entry['size'] === $manifest['size']);
                $documents[$entry['path']] = $stage.'/document-'.($index + 1);
            }

            $this->require($this->fileIdentity($path, 0600) === $before);
            $this->checkTime($deadline);

            return $consumer($database, $documents);
        } finally {
            $this->cleanStage($stage, $managed);
        }
    }

    private function retentionCandidates(string $root, int $keep, int $deadline): array
    {
        $this->require($keep >= 1 && $keep <= self::MAX_SETS);
        $sets = [];
        $enumerated = 0;

        foreach (new DirectoryIterator($root) as $entry) {
            $this->checkTime($deadline);
            $this->require(++$enumerated <= 256);
            $name = $entry->getFilename();

            if (preg_match('/\A([0-9a-f]{32})\.smsbackup\z/', $name, $matches) !== 1) {
                continue;
            }

            $this->require(count($sets) < self::MAX_SETS);
            $id = $matches[1];
            $identity = $this->fileIdentity($root.'/'.$name, 0600);
            $this->restore($root, $id, $deadline, static fn (): bool => true);
            $this->require($identity === $this->fileIdentity($root.'/'.$name, 0600));
            $sets[$id] = $identity['mtime'];
        }

        // Stable tie-breaker for sets created in the same second.
        uksort($sets, static fn (string $left, string $right): int => ($sets[$right] <=> $sets[$left]) ?: strcmp($right, $left));

        return array_slice(array_keys($sets), $keep);
    }

    private function inventory(string $database, int $deadline): array
    {
        $this->fileIdentity($database, 0600);
        $connection = new SQLite3($database, SQLITE3_OPEN_READONLY);
        $connection->enableExceptions(true);

        try {
            $connection->busyTimeout(0);
            $connection->exec('PRAGMA trusted_schema = OFF');
            $this->require($connection->querySingle('PRAGMA integrity_check') === 'ok');
            $foreignKeys = $connection->query('PRAGMA foreign_key_check');

            try {
                $this->require($foreignKeys->fetchArray(SQLITE3_ASSOC) === false);
            } finally {
                $foreignKeys->finalize();
            }

            return $this->readInventory($connection, $deadline);
        } finally {
            $connection->close();
        }
    }

    private function readInventory(SQLite3 $connection, int $deadline): array
    {
        $rows = $connection->query('SELECT student_id, file_path, file_size FROM student_documents ORDER BY id LIMIT 129');
        $entries = [];
        $seen = [];

        try {
            while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                $this->checkTime($deadline);
                $student = $row['student_id'];
                $path = $row['file_path'];
                $size = $row['file_size'];
                $this->require(count($entries) < self::MAX_DOCUMENTS
                    && is_int($student) && $student > 0 && is_string($path) && strlen($path) <= 200
                    && StudentDocumentPath::isValid($student, $path)
                    && is_int($size) && $size >= 1 && $size <= 5242880 && ! isset($seen[$path]));
                $seen[$path] = true;
                $entries[] = ['student_id' => $student, 'path' => $path, 'size' => $size];
            }
        } finally {
            $rows->finalize();
        }

        return $entries;
    }

    private function document(string $fixture, array $entry): string
    {
        $current = $fixture.'/documents';
        $this->directory($current);
        $parts = explode('/', $entry['path']);
        $last = array_pop($parts);

        foreach ($parts as $part) {
            $current .= '/'.$part;
            $this->directory($current);
        }

        $path = $current.'/'.$last;
        $this->require($this->fileIdentity($path, 0600)['size'] === $entry['size']);

        return $path;
    }

    private function stage(string $root): string
    {
        $path = $root.'/drill-'.bin2hex(random_bytes(16));
        $this->require(@mkdir($path, 0700));
        $this->directory($path);

        return $path;
    }

    private function cleanStage(string $stage, array $managed): void
    {
        $this->directory($stage);
        $complete = true;

        foreach ($managed as $file) {
            $path = $stage.'/'.$file;

            if (@lstat($path) !== false && ! @unlink($path)) {
                $complete = false;
            }
        }

        $this->require(@rmdir($stage) && $complete);
    }

    private function directory(string $path): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $this->require(is_array($stat) && ($stat['mode'] & 0177777) === 0040700
            && $stat['uid'] === posix_geteuid() && @realpath($path) === $path);
    }

    private function fileIdentity(string $path, int $mode): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $this->require(is_array($stat) && ($stat['mode'] & 0177777) === (0100000 | $mode)
            && $stat['uid'] === posix_geteuid() && $stat['nlink'] === 1 && @realpath($path) === $path);

        return $this->identity($stat);
    }

    private function identity(array|false $stat): array
    {
        $this->require(is_array($stat));

        return array_intersect_key($stat, array_flip(['dev', 'ino', 'mode', 'uid', 'nlink', 'size', 'mtime', 'ctime']));
    }

    private function maximum(): int
    {
        return (int) $this->config->get('backup.max_bytes');
    }

    private function key(): string
    {
        $key = base64_decode(substr($this->config->get('backup.encryption_key'), 7), true);
        $this->require(is_string($key) && strlen($key) === 32);

        return $key;
    }

    private function checkTime(int $deadline): void
    {
        $this->require(hrtime(true) < $deadline);
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw new BackupCaptureException('Isolated recovery boundary rejected.');
        }
    }
}
