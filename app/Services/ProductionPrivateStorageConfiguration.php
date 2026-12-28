<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;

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
    public function violations(): array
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

        if ($this->config->get('filesystems.links') !== [public_path('storage') => storage_path('app/public')]
            || ! $this->validPublicLink()) {
            $violations['FILESYSTEM_LINKS'] = 'Allow only the approved public storage link.';
        }

        foreach (array_diff_key($disks, array_flip(['local', 'student_documents', 'public'])) as $disk) {
            if (! is_array($disk)) {
                $violations['FILESYSTEM_PRIVATE_ALIASES'] = 'Remove unverified filesystem aliases that could expose private storage.';

                break;
            }

            if (($disk['driver'] ?? null) === 'scoped'
                || (($disk['driver'] ?? null) === 'local' && $this->overlapsKnownPrivateRoot($disk['root'] ?? null))) {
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
            if (@is_link($directory) || (@file_exists($directory) && ! @is_dir($directory))) {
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

    private function validPublicLink(): bool
    {
        $link = public_path('storage');
        clearstatcache(true);

        if (@is_link($link)) {
            $target = @realpath(storage_path('app/public'));

            return $target !== false && @realpath($link) === $target;
        }

        // Deployment preflight does not create the optional public link.
        return ! @file_exists($link);
    }

    private function overlapsKnownPrivateRoot(mixed $path): bool
    {
        if (! is_string($path) || $path === '' || str_contains($path, "\0")) {
            return true;
        }

        $normalized = self::normalizePath($path);

        // Reject ambiguous paths instead of guessing how an adapter resolves them.
        if ((! str_starts_with($normalized, '/') && ! preg_match('/\A[A-Za-z]:\//', $normalized))
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $normalized)
            || str_contains($normalized, '//')) {
            return true;
        }

        clearstatcache(true);
        $private = $this->expectedRoot('local');
        $realPrivate = @realpath($private);

        // Resolve existing ancestors even if the final directory does not exist.
        $paths = [$normalized, self::resolvedPath($path)];
        $roots = [self::normalizePath($private), $realPrivate === false ? self::resolvedPath($private) : self::normalizePath($realPrivate)];

        foreach ($paths as $candidate) {
            foreach ($roots as $root) {
                if ($candidate === $root || str_starts_with($candidate.'/', $root.'/') || str_starts_with($root.'/', $candidate.'/')) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function resolvedPath(string $path): string
    {
        $suffix = [];

        while (($resolved = @realpath($path)) === false) {
            $parent = dirname($path);

            if ($parent === $path) {
                return self::normalizePath($path.'/'.implode('/', $suffix));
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
