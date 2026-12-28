<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;
use Throwable;

class BackupConfiguration
{
    public function __construct(private readonly Repository $config) {}

    public function enabled(): bool
    {
        return $this->config->get('backup.enabled') === true;
    }

    /**
     * Read-only preflight. Never resolve a database connection, create a directory,
     * start a backup, or include resolved values in diagnostic messages.
     *
     * @return array<string, string>
     */
    public function violations(): array
    {
        $violations = [];

        if (! is_bool($this->config->get('backup.enabled'))) {
            $violations['BACKUP_ENABLED'] = 'Configure an explicit boolean backup activation setting.';
        }

        if ($this->config->get('backup.schedule_enabled') !== false) {
            $violations['BACKUP_SCHEDULE_ENABLED'] = 'Keep backup scheduling disabled until guarded scheduling is available.';
        }

        $fixtureSchedule = $this->config->get('backup.fixture_schedule_enabled', false);

        if (! is_bool($fixtureSchedule) || ($fixtureSchedule && $this->config->get('app.env') !== 'testing')) {
            $violations['BACKUP_FIXTURE_SCHEDULE_ENABLED'] = 'Keep synthetic fixture scheduling disabled outside testing.';
        }

        if (! $this->enabled()) {
            return $violations;
        }

        try {
            if (! $this->validSource()) {
                $violations['BACKUP_SOURCE_CONNECTION'] = 'Select the supported validated default database connection explicitly.';
            }

            if (! $this->validRoot($this->config->get('backup.root'))) {
                $violations['BACKUP_ROOT'] = 'Configure a separate existing canonical owner-only backup directory.';
            }
        } catch (Throwable) {
            $violations['BACKUP_CONFIGURATION'] = 'Backup source or storage configuration could not be verified.';
        }

        if (! $this->validKey()) {
            $violations['BACKUP_ENCRYPTION_KEY'] = 'Supply a dedicated canonical base64-encoded 32-byte key.';
        }

        if (! $this->boundedInteger($this->config->get('backup.timeout_seconds'), 1, 3600)) {
            $violations['BACKUP_TIMEOUT_SECONDS'] = 'Configure a canonical timeout between 1 and 3600 seconds.';
        }

        if (! $this->boundedInteger($this->config->get('backup.max_bytes'), 1048576, 107374182400)) {
            $violations['BACKUP_MAX_BYTES'] = 'Configure a canonical backup byte limit between 1 MiB and 100 GiB.';
        }

        return $violations;
    }

    private function validSource(): bool
    {
        $source = $this->config->get('backup.source_connection');
        $environment = $this->config->get('app.env');

        if (! in_array($environment, ['local', 'testing', 'production'], true)
            || ! in_array($source, ['mysql', 'sqlite'], true) || $source !== $this->config->get('database.default')) {
            return false;
        }

        if ($source === 'mysql') {
            return (new ProductionDatabaseConfiguration($this->config))->violations() === [];
        }

        if (! in_array($environment, ['local', 'testing'], true)) {
            return false;
        }

        $connection = $this->config->get('database.connections.sqlite');

        return is_array($connection)
            && ($connection['driver'] ?? null) === 'sqlite'
            && in_array($connection['url'] ?? null, [null, ''], true)
            && ($connection['foreign_key_constraints'] ?? null) === true
            && ($connection['prefix'] ?? '') === ''
            && ! array_key_exists('read', $connection)
            && ! array_key_exists('write', $connection)
            && $this->canonicalFile($connection['database'] ?? null);
    }

    private function canonicalFile(mixed $path): bool
    {
        if (! $this->canonicalPath($path)) {
            return false;
        }

        $stat = @lstat($path);

        return is_array($stat)
            && ($stat['mode'] & 0170000) === 0100000
            && $stat['nlink'] === 1
            && @is_readable($path);
    }

    private function absolutePath(mixed $path): bool
    {
        if (! is_string($path) || $path === '/' || strlen($path) > 4096
            || ! str_starts_with($path, '/') || str_contains($path, '\\')
            || preg_match('/[\x00-\x1f\x7f]/', $path) !== 0) {
            return false;
        }

        return array_intersect(explode('/', substr($path, 1)), ['', '.', '..']) === [];
    }

    private function canonicalPath(mixed $path): bool
    {
        if (! $this->absolutePath($path)) {
            return false;
        }

        clearstatcache(true);

        return @realpath($path) === $path;
    }

    private function validRoot(mixed $root): bool
    {
        if (! $this->canonicalPath($root) || ! function_exists('posix_geteuid')) {
            return false;
        }

        $stat = @lstat($root);

        if (! is_array($stat) || ($stat['mode'] & 0170000) !== 0040000
            || ($stat['mode'] & 07777) !== 0700
            || $stat['uid'] !== posix_geteuid()
            || ! @is_readable($root) || ! @is_writable($root) || ! @is_executable($root)) {
            return false;
        }

        $excluded = [base_path(), public_path(), storage_path(), database_path()];

        foreach ((array) $this->config->get('filesystems.disks', []) as $disk) {
            if (is_array($disk) && ($disk['driver'] ?? null) === 'local') {
                $excluded[] = $disk['root'] ?? null;
            }
        }

        if ($this->config->get('backup.source_connection') === 'sqlite') {
            $excluded[] = $this->config->get('database.connections.sqlite.database');
        }

        foreach ($excluded as $path) {
            $resolved = $this->resolveExcludedPath($path);

            if ($resolved === null || $this->overlaps($root, $path) || $this->overlaps($root, $resolved)) {
                return false;
            }
        }

        return $this->safeAncestors($root, posix_geteuid());
    }

    /**
     * Resolve existing ancestors of a possibly absent source directory.
     * Do not allow a missing child under an aliased parent to evade containment.
     */
    private function resolveExcludedPath(mixed $path): ?string
    {
        if (! $this->absolutePath($path)) {
            return null;
        }

        $current = $path;
        $suffix = [];

        while (($resolved = @realpath($current)) === false) {
            if (@lstat($current) !== false || $current === '/') {
                return null;
            }

            array_unshift($suffix, basename($current));
            $current = dirname($current);
        }

        if ($suffix === []) {
            return $resolved;
        }

        if (! @is_dir($resolved)) {
            return null;
        }

        return rtrim($resolved, '/').'/'.implode('/', $suffix);
    }

    private function overlaps(string $first, string $second): bool
    {
        $second = rtrim($second, '/');

        return $first === $second
            || str_starts_with($first, $second.'/')
            || str_starts_with($second, $first.'/');
    }

    private function safeAncestors(string $root, int $uid): bool
    {
        $parent = dirname($root);

        while (true) {
            clearstatcache(true, $parent);
            $stat = @lstat($parent);

            if (! is_array($stat) || ($stat['mode'] & 0170000) !== 0040000
                || ! in_array($stat['uid'], [0, $uid], true)) {
                return false;
            }

            if (($stat['mode'] & 0022) !== 0
                && ! ($stat['uid'] === 0 && ($stat['mode'] & 01000) !== 0)) {
                return false;
            }

            if ($parent === '/') {
                return true;
            }

            $parent = dirname($parent);
        }
    }

    private function validKey(): bool
    {
        $key = $this->decodeKey($this->config->get('backup.encryption_key'));

        if ($key === null || strlen($key) !== 32) {
            return false;
        }

        $applicationKeys = [$this->config->get('app.key'), ...(array) $this->config->get('app.previous_keys', [])];

        foreach ($applicationKeys as $applicationKey) {
            if (is_string($applicationKey)
                && hash_equals($key, $this->decodeKey($applicationKey) ?? $applicationKey)) {
                return false;
            }
        }

        return true;
    }

    private function decodeKey(mixed $key): ?string
    {
        if (! is_string($key) || ! str_starts_with($key, 'base64:') || strlen($key) > 128) {
            return null;
        }

        $encoded = substr($key, 7);
        $decoded = base64_decode($encoded, true);

        return is_string($decoded) && base64_encode($decoded) === $encoded ? $decoded : null;
    }

    private function boundedInteger(mixed $value, int $minimum, int $maximum): bool
    {
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,11}\z/', $value) === 1) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= $minimum && $value <= $maximum;
    }
}
