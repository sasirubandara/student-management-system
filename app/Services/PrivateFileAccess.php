<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PrivateFileAccess
{
    public function __construct(
        private readonly Repository $config,
        private readonly ProductionPrivateStorageConfiguration $policy,
    ) {}

    /**
     * Open an already authorized, application-validated regular private file.
     *
     * @return resource
     */
    public function open(string $name, string $path)
    {
        $production = $this->config->get('app.env') === 'production';

        abort_unless(in_array($name, ['local', 'student_documents'], true), 404);

        try {
            $verified = ! $production || $this->policy->violations(inspectPublicTree: false) === [];
        } catch (Throwable) {
            $this->unavailable();
        }

        if (! $verified) {
            $this->unavailable();
        }

        try {
            $disk = Storage::disk($name);
            $root = rtrim($disk->path(''), '/\\');
        } catch (Throwable) {
            $this->unavailable();
        }

        if ($production && ProductionPrivateStorageConfiguration::normalizePath($root) !== ProductionPrivateStorageConfiguration::normalizePath($this->policy->expectedRoot($name))) {
            $this->unavailable();
        }

        // In production check the entire chain from the configured storage
        // anchor, not just the selected disk root and its relative path.
        $anchor = $production ? storage_path() : $root;

        try {
            $before = $this->snapshot($anchor, $root, $path);
        } catch (Throwable) {
            $this->unavailable();
        }

        abort_if($before === null, 404);

        try {
            $exists = $disk->exists($path);
            $stream = $exists ? $disk->readStream($path) : null;
        } catch (Throwable) {
            $this->unavailable();
        }

        abort_unless($exists, 404);

        if (! is_resource($stream) || get_resource_type($stream) !== 'stream') {
            $this->unavailable();
        }

        try {
            $opened = @fstat($stream);
            $after = $this->snapshot($anchor, $root, $path);
        } catch (Throwable) {
            self::close($stream);

            $this->unavailable();
        }

        // Detect changed directory/file identities, symlink swaps, hard
        // links and adapters that return streams for another physical file.
        if ($before !== $after || $opened === false || end($before) !== $this->identity($opened)) {
            self::close($stream);

            abort(404);
        }

        return $stream;
    }

    /**
     * Stream an already opened file without exposing late read failures
     * after response headers have been sent.
     *
     * @param  resource  $stream
     */
    public static function send($stream): void
    {
        try {
            if (@fpassthru($stream) === false) {
                self::warn();
            }
        } catch (Throwable) {
            self::warn();
        } finally {
            self::close($stream);
        }
    }

    public static function close(mixed $stream): void
    {
        try {
            if (is_resource($stream) && get_resource_type($stream) === 'stream') {
                @fclose($stream);
            }
        } catch (Throwable) {
            self::warn();
        }
    }

    /**
     * Inspect physical directory and file identities without following a
     * symbolic link. A snapshot is compared against the opened stream and
     * a fresh snapshot before any bytes are released.
     *
     * @return array<string, array>|null
     */
    private function snapshot(string $anchor, string $root, string $path): ?array
    {
        clearstatcache(true);
        $normalize = ProductionPrivateStorageConfiguration::normalizePath(...);
        $anchor = rtrim($anchor, '/\\');

        if ($anchor === '' || $root === '' || preg_match('/[\x00-\x1f\x7f\\\\:]/', $path)) {
            return null;
        }

        $directories = [$root];
        $current = $root;

        while ($normalize($current) !== $normalize($anchor)) {
            $parent = dirname($current);

            if ($parent === $current || ! str_starts_with($normalize($current), $normalize($anchor).'/')) {
                return null;
            }

            $directories[] = $parent;
            $current = $parent;
        }

        $identities = [];

        foreach (array_reverse($directories) as $directory) {
            $metadata = @lstat($directory);

            if ($metadata === false || ($metadata['mode'] & 0170000) !== 0040000) {
                return null;
            }

            $identities[$directory] = $this->identity($metadata);
        }

        $base = @realpath($root);

        if ($base === false) {
            return null;
        }

        $segments = explode('/', $path);
        $last = count($segments) - 1;
        $absolute = $root;

        foreach ($segments as $index => $segment) {
            if (in_array($segment, ['', '.', '..'], true)
                || (DIRECTORY_SEPARATOR === '\\' && rtrim($segment, '. ') !== $segment)) {
                return null;
            }

            $absolute .= DIRECTORY_SEPARATOR.$segment;
            $metadata = @lstat($absolute);
            $expectedType = $index === $last ? 0100000 : 0040000;

            if ($metadata === false || ($metadata['mode'] & 0170000) !== $expectedType
                || ($index === $last && $metadata['nlink'] !== 1)) {
                return null;
            }

            $identities[$absolute] = $this->identity($metadata);
        }

        $resolved = @realpath($absolute);

        if ($resolved === false || ! str_starts_with($normalize($resolved), $normalize($base).'/')) {
            return null;
        }

        return $identities;
    }

    private function identity(array $metadata): array
    {
        $identity = [
            'dev' => $metadata['dev'],
            'ino' => $metadata['ino'],
            'mode' => $metadata['mode'],
        ];

        if (($metadata['mode'] & 0170000) === 0100000) {
            $identity['nlink'] = $metadata['nlink'];
            $identity['size'] = $metadata['size'];
            $identity['mtime'] = $metadata['mtime'];
            $identity['ctime'] = $metadata['ctime'];
        }

        return $identity;
    }

    private function unavailable(): never
    {
        self::warn();

        abort(503, 'Private file storage is temporarily unavailable.');
    }

    private static function warn(): void
    {
        rescue(static fn () => Log::warning('Private file access failed.'), report: false);
    }
}
