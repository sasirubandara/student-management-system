<?php

namespace App\Services;

use DirectoryIterator;
use Illuminate\Contracts\Config\Repository;
use Throwable;

class ProductionPrivateStorageConfiguration
{
    public function __construct(private readonly Repository $config) {}

    /**
     * The supported production deployment uses dedicated local roots and
     * application-authorized downloads, not generic signed storage routes.
     * Inspect configuration and existing directory metadata without creating
     * directories, resolving filesystem disks or including values in diagnostics.
     *
     * @return array<string, string>
     */
    public function violations(bool $inspectPublicTree = true): array
    {
        $violations = [];

        if ($this->config->get('filesystems.default') !== 'local') {
            $violations['FILESYSTEM_DISK'] = 'Select the verified local filesystem disk.';
        }

        $disks = $this->config->get('filesystems.disks');
        $disks = is_array($disks) ? $disks : [];

        foreach (['local' => 'FILESYSTEM_LOCAL', 'student_documents' => 'FILESYSTEM_STUDENT_DOCUMENTS'] as $name => $label) {
            $disk = $disks[$name] ?? null;

            if (! is_array($disk) || ($disk['driver'] ?? null) !== 'local') {
                $violations[$label.'_DRIVER'] = 'Configure the verified local private disk.';
            }

            $disk = is_array($disk) ? $disk : [];

            if (($disk['root'] ?? null) !== $this->expectedRoot($name)
                || ! $this->validDirectoryChain($this->expectedRoot($name), storage_path())) {
                $violations[$label.'_ROOT'] = 'Use the dedicated private storage directory without symbolic links.';
            }

            if (($disk['visibility'] ?? null) !== 'private' || ($disk['directory_visibility'] ?? null) !== 'private') {
                $violations[$label.'_VISIBILITY'] = 'Require private file and directory visibility.';
            }

            if (($disk['serve'] ?? null) !== false) {
                $violations[$label.'_SERVE'] = 'Disable generic signed file serving and uploads.';
            }

            if (($disk['url'] ?? null) !== null) {
                $violations[$label.'_URL'] = 'Do not configure a public URL for private storage.';
            }

            if (($disk['throw'] ?? null) !== true) {
                $violations[$label.'_THROW'] = 'Enable explicit filesystem failure handling.';
            }

            if (($disk['report'] ?? null) !== false) {
                $violations[$label.'_REPORT'] = 'Disable raw filesystem exception reporting.';
            }

            if (array_diff(array_keys($disk), ['driver', 'root', 'visibility', 'directory_visibility', 'serve', 'url', 'throw', 'report']) !== []) {
                $violations[$label.'_OPTIONS'] = 'Remove unverified private disk overrides.';
            }
        }

        $public = $disks['public'] ?? null;
        $public = is_array($public) ? $public : [];

        if (($public['driver'] ?? null) !== 'local') {
            $violations['FILESYSTEM_PUBLIC_DRIVER'] = 'Use the verified local public disk.';
        }

        if (($public['root'] ?? null) !== storage_path('app/public')
            || ! $this->validDirectoryChain(storage_path('app/public'), storage_path())
            || ! $this->validDirectoryChain(public_path(), public_path())
            || $this->overlapsKnownPrivateRoot(storage_path('app/public'))
            || $this->overlapsKnownPrivateRoot(public_path())) {
            $violations['FILESYSTEM_PUBLIC_ROOT'] = 'Keep public storage separate from the private roots.';
        }

        if (array_diff(array_keys($public), ['driver', 'root', 'visibility', 'directory_visibility', 'serve', 'url', 'throw', 'report']) !== []
            || (array_key_exists('serve', $public) && $public['serve'] !== false)) {
            $violations['FILESYSTEM_PUBLIC_OPTIONS'] = 'Remove unverified public disk overrides.';
        }

        if ($this->config->get('filesystems.links') !== [public_path('storage') => storage_path('app/public')]
            || ! $this->validPublicLink()) {
            $violations['FILESYSTEM_LINKS'] = 'Allow only the approved public storage link.';
        }

        // Walk public trees only during explicit deployment verification. A
        // request must never enumerate potentially large public asset trees.
        if ($inspectPublicTree && (! $this->safePublicTree(public_path(), public_path('storage'))
            || ! $this->safePublicTree(storage_path('app/public')))) {
            $violations['FILESYSTEM_PUBLIC_TREE'] = 'Remove unapproved links, special files and unreadable entries from public storage.';
        }

        foreach (array_diff_key($disks, array_flip(['local', 'student_documents', 'public'])) as $name => $disk) {
            if (! is_array($disk)) {
                $violations['FILESYSTEM_PRIVATE_ALIASES'] = 'Remove unverified filesystem aliases that could expose private storage.';

                break;
            }

            $driver = $disk['driver'] ?? null;
            $verifiedCloudTemplate = $name === 's3' && $driver === 's3' && ($disk['serve'] ?? false) === false;
            $safeLocalAlias = $driver === 'local'
                && ! $this->overlapsKnownPrivateRoot($disk['root'] ?? null)
                && array_diff(array_keys($disk), ['driver', 'root', 'visibility', 'directory_visibility', 'serve', 'url', 'throw', 'report']) === [];

            if (! $verifiedCloudTemplate && ! $safeLocalAlias) {
                $violations['FILESYSTEM_PRIVATE_ALIASES'] = 'Remove unverified filesystem aliases that could expose private storage.';

                break;
            }
        }

        return $violations;
    }

    public function expectedRoot(string $disk): string
    {
        return match ($disk) {
            'local' => storage_path('app/private'),
            'student_documents' => storage_path('app/private/student-documents'),
        };
    }

    private function validDirectoryChain(string $directory, string $anchor): bool
    {
        clearstatcache(true);

        do {
            $metadata = @lstat($directory);

            if ($metadata === false) {
                if (! $this->verifiedMissingPath($directory)) {
                    return false;
                }
            } elseif (($metadata['mode'] & 0170000) !== 0040000
                || ! @is_readable($directory)
                || (DIRECTORY_SEPARATOR === '/' && ! @is_executable($directory))) {
                return false;
            }

            if (self::normalizePath($directory) === self::normalizePath($anchor)) {
                return true;
            }

            $parent = dirname($directory);

            if ($parent === $directory) {
                return false;
            }

            $directory = $parent;
        } while (true);
    }

    /**
     * Distinguish a missing path from one that cannot be inspected. Never
     * assume a failed stat means absence when the parent cannot be read.
     */
    private function verifiedMissingPath(string $path): bool
    {
        $parent = dirname($path);

        if ($parent === $path) {
            return false;
        }

        $metadata = @lstat($parent);

        if ($metadata === false) {
            return $this->verifiedMissingPath($parent);
        }

        if (($metadata['mode'] & 0170000) !== 0040000) {
            return false;
        }

        $entries = @scandir($parent);

        return is_array($entries) && ! in_array(basename($path), $entries, true);
    }

    private function safePublicTree(string $root, ?string $approvedLink = null): bool
    {
        clearstatcache(true);

        if (! @is_dir($root)) {
            return $this->verifiedMissingPath($root);
        }

        if (@is_link($root)) {
            return false;
        }

        // Bound preflight resource use and never follow symbolic links.
        $directories = [$root];
        $remaining = 100000;

        try {
            while ($directories !== []) {
                $directory = array_pop($directories);

                $directoryMetadata = @lstat($directory);

                if ($directoryMetadata === false || ($directoryMetadata['mode'] & 0170000) !== 0040000) {
                    return false;
                }

                foreach (new DirectoryIterator($directory) as $entry) {
                    if ($entry->isDot()) {
                        continue;
                    }

                    if (--$remaining < 0) {
                        return false;
                    }

                    $path = $entry->getPathname();

                    $metadata = @lstat($path);

                    if ($metadata === false) {
                        return false;
                    }

                    $type = $metadata['mode'] & 0170000;

                    if ($type === 0120000) {
                        if ($approvedLink === null || self::normalizePath($path) !== self::normalizePath($approvedLink) || ! $this->validPublicLink()) {
                            return false;
                        }

                        continue;
                    }

                    if ($type === 0040000) {
                        $directories[] = $path;
                    } elseif ($type !== 0100000 || $metadata['nlink'] !== 1 || ! $entry->isReadable()) {
                        return false;
                    }
                }
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    private function validPublicLink(): bool
    {
        $link = public_path('storage');
        clearstatcache(true);

        if (@is_link($link)) {
            $target = @realpath(storage_path('app/public'));

            return $target !== false && @realpath($link) === $target;
        }

        // Deployment preflight does not create the optional public link.
        return $this->verifiedMissingPath($link);
    }

    private function overlapsKnownPrivateRoot(mixed $path): bool
    {
        if (! is_string($path) || $path === '' || preg_match('/[\x00-\x1f\x7f]/', $path) || (DIRECTORY_SEPARATOR === '/' && str_contains($path, '\\'))) {
            return true;
        }

        $normalized = self::normalizePath($path);

        // Reject ambiguous paths instead of guessing how an adapter resolves them.
        $absolute = DIRECTORY_SEPARATOR === '\\'
            ? preg_match('/\A[a-z]:\//', $normalized) === 1
            : str_starts_with($normalized, '/');

        if (! $absolute || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $normalized)
            || str_contains($normalized, '//')) {
            return true;
        }

        clearstatcache(true);
        $private = $this->expectedRoot('local');
        $realPrivate = @realpath($private);

        // Resolve existing ancestors even if the final directory does not exist.
        $resolved = self::resolvedPath(rtrim($path, '/\\'));
        $resolvedPrivate = $realPrivate === false ? self::resolvedPath($private) : self::normalizePath($realPrivate);

        if ($resolved === null || $resolvedPrivate === null) {
            return true;
        }

        $paths = [$normalized, $resolved];
        $roots = [self::normalizePath($private), $resolvedPrivate];

        foreach ($paths as $candidate) {
            foreach ($roots as $root) {
                if ($candidate === $root || str_starts_with($candidate.'/', $root.'/') || str_starts_with($root.'/', $candidate.'/')) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function resolvedPath(string $path): ?string
    {
        $suffix = [];

        while (($resolved = @realpath($path)) === false) {
            if (@is_link($path) || @file_exists($path)) {
                return null;
            }

            $parent = dirname($path);

            if ($parent === $path) {
                return null;
            }

            array_unshift($suffix, basename($path));
            $path = $parent;
        }

        return self::normalizePath($resolved.'/'.implode('/', $suffix));
    }

    public static function normalizePath(string $path): string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower(str_replace('\\', '/', $path));
        }

        return rtrim($path, '/');
    }
}
