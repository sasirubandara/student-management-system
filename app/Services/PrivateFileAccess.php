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
     * Open an already authorized, application-validated private file before
     * constructing a response. Only a regular file under the resolved disk
     * root may be streamed; reject symbolic links along the entire relative path.
     *
     * @return resource
     */
    public function open(string $name, string $path)
    {
        $production = $this->config->get('app.env') === 'production';

        abort_unless(in_array($name, ['local', 'student_documents'], true), 404);

        if ($production && $this->policy->violations() !== []) {
            $this->unavailable();
        }

        try {
            $disk = Storage::disk($name);
            $root = $disk->path('');
        } catch (Throwable) {
            $this->unavailable();
        }

        if ($production && ProductionPrivateStorageConfiguration::normalizePath($root) !== ProductionPrivateStorageConfiguration::normalizePath($this->policy->expectedRoot($name))) {
            $this->unavailable();
        }

        $absolute = $this->regularFilePath($root, $path);
        abort_if($absolute === null, 404);

        $before = @stat($absolute);
        abort_unless(is_array($before), 404);

        try {
            $exists = $disk->exists($path);
            $stream = $exists ? $disk->readStream($path) : null;
        } catch (Throwable) {
            $this->unavailable();
        }

        abort_unless($exists, 404);

        if (! is_resource($stream)) {
            $this->unavailable();
        }

        try {
            $opened = @fstat($stream);
            $current = $this->regularFilePath($root, $path);
            $after = $current === null ? false : @stat($current);
        } catch (Throwable) {
            fclose($stream);

            $this->unavailable();
        }

        // Recheck the path and opened inode before exposing any data. This
        // also detects a disk adapter returning a stream for a different file.
        if (! $this->sameFile($before, $opened) || ! $this->sameFile($before, $after)) {
            fclose($stream);

            abort(404);
        }

        return $stream;
    }

    /**
     * Stream an already opened file without allowing a late filesystem
     * exception to expose its details after the response headers are sent.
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
            fclose($stream);
        }
    }

    private function regularFilePath(string $root, string $path): ?string
    {
        clearstatcache(true);
        $root = rtrim($root, '/\\');

        if ($root === '' || @is_link($root) || ! @is_dir($root)) {
            return null;
        }

        $base = @realpath($root);

        if ($base === false || str_contains($path, '\\') || str_contains($path, "\0")) {
            return null;
        }

        $absolute = $root;

        foreach (explode('/', $path) as $segment) {
            if (in_array($segment, ['', '.', '..'], true)) {
                return null;
            }

            $absolute .= DIRECTORY_SEPARATOR.$segment;

            if (@is_link($absolute)) {
                return null;
            }
        }

        $resolved = @realpath($absolute);

        if ($resolved === false || ! @is_file($absolute)
            || ! str_starts_with(ProductionPrivateStorageConfiguration::normalizePath($resolved), ProductionPrivateStorageConfiguration::normalizePath($base).'/')) {
            return null;
        }

        return $absolute;
    }

    private function sameFile(array $expected, array|false $actual): bool
    {
        return is_array($actual)
            && $expected['dev'] === $actual['dev']
            && $expected['ino'] === $actual['ino']
            && ($actual['mode'] & 0170000) === 0100000;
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
