<?php

namespace App\Services;

use Closure;
use DirectoryIterator;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Guard mutations of verified local private storage. Physical identity checks
 * supplement, but cannot replace, trusted operating-system permissions.
 */
class PrivateStorageMutation
{
    public function __construct(
        private readonly Repository $config,
        private readonly ProductionPrivateStorageConfiguration $policy,
    ) {}

    public function configurationViolations(): array
    {
        try {
            return $this->production() ? $this->policy->violations(inspectPublicTree: false) : [];
        } catch (Throwable) {
            return ['FILESYSTEM_PRIVATE_STORAGE' => 'Verify the private filesystem configuration.'];
        }
    }

    public function assertConfiguration(): void
    {
        if ($this->configurationViolations() !== []) {
            throw new PrivateStorageMutationException;
        }
    }

    public function upload(string $name, string $path, UploadedFile $file, Closure $cleanupFailed): array
    {
        try {
            $source = $file->getRealPath();
            $digest = $source === false ? false : @hash_file('sha256', $source);

            if ($digest === false) {
                throw new PrivateStorageMutationException;
            }
        } catch (Throwable) {
            throw new PrivateStorageMutationException;
        }

        return $this->write(
            $name,
            $path,
            $digest,
            static fn (FilesystemAdapter $disk): bool => $disk->putFileAs(dirname($path), $file, basename($path)) === $path,
            $cleanupFailed,
        );
    }

    public function put(string $name, string $path, string $content, Closure $cleanupFailed): array
    {
        return $this->write(
            $name,
            $path,
            hash('sha256', $content),
            static fn (FilesystemAdapter $disk): bool => $disk->put($path, $content),
            $cleanupFailed,
        );
    }

    /**
     * A deferred cleanup must never act on a different physical file.
     */
    public function capture(string $name, string $path): array
    {
        try {
            [, $anchor, $root] = $this->resolve($name);

            return $this->inspect($anchor, $root, $path);
        } catch (Throwable) {
            throw new PrivateStorageMutationException;
        }
    }

    public function remove(string $name, string $path, array $expected): void
    {
        try {
            [$disk, $anchor, $root] = $this->resolve($name);
            $current = $this->inspect($anchor, $root, $path);

            if ($current['absolute'] !== $expected['absolute'] || ! $this->sameExistingDirectories($expected, $current)) {
                throw new PrivateStorageMutationException;
            }

            if ($current['file'] === null) {
                return;
            }

            if ($current !== $expected) {
                throw new PrivateStorageMutationException;
            }

            $disk->delete($path);
            $this->assertConfiguration();
            $after = $this->inspect($anchor, $root, $path);

            if ($after['file'] !== null || ! $this->sameExistingDirectories($current, $after) || $disk->exists($path)) {
                throw new PrivateStorageMutationException;
            }
        } catch (Throwable) {
            throw new PrivateStorageMutationException;
        }
    }

    /**
     * Validate the entire adapter listing against physical files before
     * deleting any file, then verify actual removal.
     */
    public function removeReportDirectory(string $directory, Closure $validFile): void
    {
        try {
            [$disk, $anchor, $root] = $this->resolve('local');
            $before = $this->inspect($anchor, $root, $directory, directory: true);
            $physical = $this->reportFiles($anchor, $root, $directory, $validFile);
            $listed = $disk->allFiles($directory);

            if (! is_array($listed) || ! array_is_list($listed)) {
                throw new PrivateStorageMutationException;
            }

            foreach ($listed as $file) {
                if (! is_string($file) || ! $validFile($file)) {
                    throw new PrivateStorageMutationException;
                }
            }

            $paths = array_keys($physical);
            sort($paths);
            sort($listed);

            if ($paths !== $listed || $before !== $this->inspect($anchor, $root, $directory, directory: true)) {
                throw new PrivateStorageMutationException;
            }

            foreach ($physical as $path => $snapshot) {
                $this->remove('local', $path, $snapshot);
            }

            if ($before !== $this->inspect($anchor, $root, $directory, directory: true)
                || $this->reportFiles($anchor, $root, $directory, $validFile) !== []
                || $disk->allFiles($directory) !== []
                || $before !== $this->inspect($anchor, $root, $directory, directory: true)) {
                throw new PrivateStorageMutationException;
            }
        } catch (Throwable) {
            throw new PrivateStorageMutationException;
        }
    }

    private function write(string $name, string $path, string $digest, Closure $writer, Closure $cleanupFailed): array
    {
        $reservation = null;

        try {
            [$disk, $anchor, $root] = $this->resolve($name);
            $before = $this->inspect($anchor, $root, $path);

            if ($before['file'] !== null || $disk->exists($path)) {
                throw new PrivateStorageMutationException;
            }

            $reservation = $this->reserve($anchor, $root, $path, $before);

            if (! $writer($disk)) {
                throw new PrivateStorageMutationException;
            }

            $this->assertConfiguration();
            $written = $this->inspect($anchor, $root, $path);

            if (! $this->sameReservation($reservation, $written)
                || ($this->production() && DIRECTORY_SEPARATOR === '/' && ($written['file']['mode'] & 0077) !== 0)
                || ! hash_equals($digest, $this->digest($written))
                || $written !== $this->inspect($anchor, $root, $path)) {
                throw new PrivateStorageMutationException;
            }

            return $written;
        } catch (Throwable) {
            if ($reservation !== null) {
                try {
                    $current = $this->capture($name, $path);

                    if ($current['file'] !== null) {
                        if (! $this->sameReservation($reservation, $current)) {
                            throw new PrivateStorageMutationException;
                        }

                        $this->remove($name, $path, $current);
                    }
                } catch (Throwable) {
                    rescue($cleanupFailed, report: false);
                }
            }

            // Do not chain backend exception details into HTTP or queue logs.
            throw new PrivateStorageMutationException;
        }
    }

    private function reserve(string $anchor, string $root, string $path, array $before): array
    {
        $mask = umask(0077);
        $stream = null;

        try {
            foreach ($before['directories'] as $directory => $identity) {
                if ($identity === null) {
                    $current = $this->inspect($anchor, $root, $path);

                    if ($current['file'] !== null || ! $this->sameExistingDirectories($before, $current)) {
                        throw new PrivateStorageMutationException;
                    }

                    if ($current['directories'][$directory] === null) {
                        @mkdir($directory, 0700);
                    }
                }
            }

            $ready = $this->inspect($anchor, $root, $path);

            if ($ready['file'] !== null || ! $this->sameExistingDirectories($before, $ready)) {
                throw new PrivateStorageMutationException;
            }

            $stream = @fopen($ready['absolute'], 'x+b');

            if ($stream === false) {
                throw new PrivateStorageMutationException;
            }

            $metadata = @fstat($stream);
            $reserved = $this->inspect($anchor, $root, $path);

            if ($metadata === false || $reserved['file'] !== $this->identity($metadata)
                || ! $this->sameExistingDirectories($ready, $reserved)) {
                throw new PrivateStorageMutationException;
            }

            return $reserved;
        } finally {
            PrivateFileAccess::close($stream);
            umask($mask);
        }
    }

    private function digest(array $snapshot): string
    {
        $stream = @fopen($snapshot['absolute'], 'rb');

        if ($stream === false) {
            throw new PrivateStorageMutationException;
        }

        try {
            $metadata = @fstat($stream);

            if ($metadata === false || $snapshot['file'] !== $this->identity($metadata)) {
                throw new PrivateStorageMutationException;
            }

            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $stream);
            $after = @fstat($stream);

            if ($bytes !== $metadata['size'] || $after === false || $this->identity($after) !== $snapshot['file']) {
                throw new PrivateStorageMutationException;
            }

            return hash_final($hash);
        } finally {
            PrivateFileAccess::close($stream);
        }
    }

    private function sameReservation(array $reservation, array $current): bool
    {
        return $reservation['absolute'] === $current['absolute']
            && $reservation['directories'] === $current['directories']
            && $current['file'] !== null
            && $reservation['file']['dev'] === $current['file']['dev']
            && $reservation['file']['ino'] === $current['file']['ino'];
    }

    private function sameExistingDirectories(array $before, array $after): bool
    {
        foreach ($before['directories'] as $directory => $identity) {
            if ($identity !== null && ($after['directories'][$directory] ?? null) !== $identity) {
                return false;
            }
        }

        return true;
    }

    private function resolve(string $name): array
    {
        $this->assertConfiguration();

        if (! in_array($name, ['local', 'student_documents'], true)) {
            throw new PrivateStorageMutationException;
        }

        $disk = Storage::disk($name);
        $root = rtrim($disk->path(''), '/\\');

        if ($root === '' || ($this->production() && ProductionPrivateStorageConfiguration::normalizePath($root)
            !== ProductionPrivateStorageConfiguration::normalizePath($this->policy->expectedRoot($name)))) {
            throw new PrivateStorageMutationException;
        }

        return [$disk, $this->production() ? rtrim(storage_path(), '/\\') : $root, $root];
    }

    private function production(): bool
    {
        return $this->config->get('app.env') === 'production';
    }

    /**
     * Inspect the complete path from the storage anchor, allowing verified
     * absence but no symbolic links, special files or hardlinks.
     */
    private function inspect(string $anchor, string $root, string $path, bool $directory = false): array
    {
        clearstatcache(true);
        $normalize = ProductionPrivateStorageConfiguration::normalizePath(...);

        if ($anchor === '' || ! preg_match('~\A[A-Za-z0-9_-]+(?:[.][A-Za-z0-9_-]+)?(?:/[A-Za-z0-9_-]+(?:[.][A-Za-z0-9_-]+)?)*\z~', $path)) {
            throw new PrivateStorageMutationException;
        }

        $chain = [$root];
        $current = $root;

        while ($normalize($current) !== $normalize($anchor)) {
            $parent = dirname($current);

            if ($parent === $current || ! str_starts_with($normalize($current), $normalize($anchor).'/')) {
                throw new PrivateStorageMutationException;
            }

            $chain[] = $parent;
            $current = $parent;
        }

        $chain = array_reverse($chain);
        $absolute = $root;
        $segments = explode('/', $path);
        $last = count($segments) - 1;

        foreach ($segments as $index => $segment) {
            $absolute .= DIRECTORY_SEPARATOR.$segment;

            if ($directory || $index !== $last) {
                $chain[] = $absolute;
            }
        }

        $directories = [];
        $missing = false;

        foreach ($chain as $entry) {
            $metadata = $missing ? false : @lstat($entry);

            if ($metadata === false) {
                if (! $missing && ! $this->verifiedMissing($entry)) {
                    throw new PrivateStorageMutationException;
                }

                $missing = true;
                $directories[$entry] = null;

                continue;
            }

            if (($metadata['mode'] & 0170000) !== 0040000) {
                throw new PrivateStorageMutationException;
            }

            $directories[$entry] = $this->identity($metadata);
        }

        $file = null;

        if (! $directory && ! $missing) {
            $metadata = @lstat($absolute);

            if ($metadata === false) {
                if (! $this->verifiedMissing($absolute)) {
                    throw new PrivateStorageMutationException;
                }
            } else {
                if (($metadata['mode'] & 0170000) !== 0100000 || $metadata['nlink'] !== 1) {
                    throw new PrivateStorageMutationException;
                }

                $file = $this->identity($metadata);
            }
        }

        return [
            'absolute' => $absolute,
            'directories' => $directories,
            'file' => $file,
            'exists' => $directory ? ! $missing : $file !== null,
        ];
    }

    private function verifiedMissing(string $path): bool
    {
        $parent = dirname($path);

        if ($parent === $path) {
            return false;
        }

        $metadata = @lstat($parent);

        if ($metadata === false) {
            return $this->verifiedMissing($parent);
        }

        if (($metadata['mode'] & 0170000) !== 0040000) {
            return false;
        }

        $entries = @scandir($parent);

        return is_array($entries) && ! in_array(basename($path), $entries, true);
    }

    private function identity(array $metadata): array
    {
        $identity = ['dev' => $metadata['dev'], 'ino' => $metadata['ino'], 'mode' => $metadata['mode']];

        if (($metadata['mode'] & 0170000) === 0100000) {
            $identity['nlink'] = $metadata['nlink'];
            $identity['size'] = $metadata['size'];
            $identity['mtime'] = $metadata['mtime'];
            $identity['ctime'] = $metadata['ctime'];
        }

        return $identity;
    }

    private function reportFiles(string $anchor, string $root, string $directory, Closure $validFile): array
    {
        $snapshot = $this->inspect($anchor, $root, $directory, directory: true);

        if (! $snapshot['exists']) {
            return [];
        }

        $pending = [$directory];
        $files = [];
        $remaining = 100000;

        while ($pending !== []) {
            $relative = array_pop($pending);
            $current = $this->inspect($anchor, $root, $relative, directory: true);

            if (! $current['exists']) {
                throw new PrivateStorageMutationException;
            }

            foreach (new DirectoryIterator($current['absolute']) as $entry) {
                if ($entry->isDot()) {
                    continue;
                }

                if (--$remaining < 0 || $entry->isLink()) {
                    throw new PrivateStorageMutationException;
                }

                $path = $relative.'/'.$entry->getFilename();

                if ($entry->isDir()) {
                    $pending[] = $path;
                } elseif (! $validFile($path)) {
                    throw new PrivateStorageMutationException;
                } else {
                    $file = $this->inspect($anchor, $root, $path);

                    if ($file['file'] === null) {
                        throw new PrivateStorageMutationException;
                    }

                    $files[$path] = $file;
                }
            }
        }

        return $files;
    }
}
