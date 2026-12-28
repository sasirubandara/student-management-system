<?php

namespace App\Services;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Symfony\Component\Process\Process;
use Throwable;

class BackupSqliteCapture
{
    public function __construct(
        private readonly Repository $config,
        private readonly BackupConfiguration $configuration,
    ) {}

    /**
     * Consume a temporary, plaintext snapshot of an explicitly isolated test
     * database. No persistent backup is published. The consumer must finish
     * synchronously; the snapshot is removed even when it throws.
     */
    public function withSnapshot(Closure $consumer): mixed
    {
        $stage = null;
        $identity = null;

        try {
            if ($this->config->get('app.env') !== 'testing'
                || ! $this->configuration->enabled()
                || $this->config->get('backup.source_connection') !== 'sqlite'
                || $this->configuration->violations() !== []) {
                throw new BackupCaptureException('Isolated SQLite capture configuration is not valid.');
            }

            $root = $this->config->get('backup.root');
            $source = $this->config->get('database.connections.sqlite.database');
            $maximum = (int) $this->config->get('backup.max_bytes');
            $rootIdentity = $this->identity($root, 0040000);
            $sourceIdentity = $this->identity($source, 0100000);
            $path = $root.'/capture-'.bin2hex(random_bytes(16));

            if (! @mkdir($path, 0700)) {
                throw new BackupCaptureException('Private snapshot staging could not be created.');
            }

            $stage = $path;
            $identity = $this->identity($stage, 0040000);
            $destination = $stage.'/snapshot.sqlite';

            $mask = umask(0077);

            try {
                $stream = @fopen($destination, 'x+b');
            } finally {
                umask($mask);
            }

            if (! is_resource($stream)) {
                throw new BackupCaptureException('Private snapshot output could not be reserved.');
            }

            fclose($stream);
            $destinationIdentity = $this->identity($destination, 0100000);

            if (! $this->privateMode($stage, 0700) || ! $this->privateMode($destination, 0600)
                || $this->identity($root, 0040000) !== $rootIdentity
                || $this->identity($source, 0100000) !== $sourceIdentity) {
                throw new BackupCaptureException('Snapshot path identity could not be verified.');
            }

            // A dedicated child permits a real deadline even if the native
            // SQLite backup call is blocked by a database lock.
            $process = new Process([
                PHP_BINARY,
                base_path('scripts/backup/sqlite-snapshot.php'),
                $source,
                $destination,
                (string) $maximum,
            ], null, ['SMS_ISOLATED_SQLITE_CAPTURE' => '1']);
            $process->setTimeout((int) $this->config->get('backup.timeout_seconds'));
            $process->disableOutput();
            $process->mustRun();

            clearstatcache(true, $destination);
            $bytes = @filesize($destination);

            if ($this->identity($root, 0040000) !== $rootIdentity
                || $this->identity($source, 0100000) !== $sourceIdentity
                || $this->identity($stage, 0040000) !== $identity
                || $this->identity($destination, 0100000) !== $destinationIdentity
                || ! $this->privateMode($destination, 0600)
                || ! is_int($bytes) || $bytes < 1 || $bytes > $maximum) {
                throw new BackupCaptureException('Snapshot output could not be verified.');
            }

            return $consumer($destination);
        } catch (Throwable) {
            // Do not retain a previous exception; child diagnostics and
            // consumer exceptions may include data or filesystem paths.
            throw new BackupCaptureException('Isolated SQLite snapshot capture failed.');
        } finally {
            if ($stage !== null && ! $this->removeStage($stage, $identity)) {
                throw new BackupCaptureException('Private snapshot cleanup could not be verified.');
            }
        }
    }

    private function identity(string $path, int $type): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        if (! is_array($stat) || ($stat['mode'] & 0170000) !== $type
            || @realpath($path) !== $path
            || ($type === 0100000 && $stat['nlink'] !== 1)) {
            throw new BackupCaptureException('Snapshot path identity could not be verified.');
        }

        return [$stat['dev'], $stat['ino']];
    }

    private function privateMode(string $path, int $mode): bool
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return is_array($stat) && ($stat['mode'] & 07777) === $mode
            && $stat['uid'] === posix_geteuid();
    }

    private function removeStage(string $stage, ?array $identity): bool
    {
        try {
            if ($identity === null || $this->identity($stage, 0040000) !== $identity) {
                return false;
            }

            $entries = @scandir($stage);

            if (! is_array($entries)) {
                return false;
            }

            $entries = array_diff($entries, ['.', '..']);
            $managed = ['snapshot.sqlite', 'snapshot.sqlite-journal', 'snapshot.sqlite-wal', 'snapshot.sqlite-shm'];
            $complete = array_diff($entries, $managed) === [];

            // Unknown entries must not prevent removal of the known temporary
            // snapshot. Never recurse into or delete an unrecognized entry.
            foreach (array_intersect($managed, $entries) as $name) {
                if ($this->identity($stage, 0040000) !== $identity) {
                    return false;
                }

                if (! @unlink($stage.'/'.$name)) {
                    $complete = false;
                }
            }

            return $complete && $this->identity($stage, 0040000) === $identity && @rmdir($stage);
        } catch (Throwable) {
            return false;
        }
    }
}
