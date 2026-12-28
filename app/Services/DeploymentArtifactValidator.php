<?php

namespace App\Services;

use Illuminate\Foundation\Application;
use Throwable;

class DeploymentArtifactValidator
{
    private const MAX_MANIFEST_BYTES = 1048576;

    private const REQUIRED_ENTRIES = ['resources/css/app.css', 'resources/js/app.js'];

    public function __construct(private readonly Application $app) {}

    /**
     * Inspect release artifacts only; do not rebuild caches, execute files,
     * mutate application state or contact database and queue backends.
     *
     * @return array<string, string>
     */
    public function violations(): array
    {
        $violations = [];

        foreach ([
            'CONFIG_CACHE' => [$this->app->getCachedConfigPath(), 'Build the production configuration cache.'],
            'ROUTE_CACHE' => [$this->app->getCachedRoutesPath(), 'Build the production route cache.'],
            'EVENT_CACHE' => [$this->app->getCachedEventsPath(), 'Build the production event cache.'],
        ] as $label => [$path, $message]) {
            if (! $this->readableFile($path)) {
                $violations[$label] = $message;
            }
        }

        $hot = $this->app->publicPath('hot');

        if (file_exists($hot) || is_link($hot)) {
            $violations['VITE_HOT_FILE'] = 'Remove the Vite development-server hot file from the release.';
        }

        if (! $this->validManifest()) {
            $violations['VITE_MANIFEST'] = 'Build and deploy the complete production Vite asset manifest and referenced files.';
        }

        return $violations;
    }

    private function readableFile(string $path, bool $allowEmpty = false): bool
    {
        clearstatcache(true, $path);

        if (is_link($path) || ! is_file($path) || ! is_readable($path)) {
            return false;
        }

        $size = @filesize($path);

        return $size !== false && ($allowEmpty || $size > 0);
    }

    private function validManifest(): bool
    {
        $build = $this->app->publicPath('build');
        $path = $build.DIRECTORY_SEPARATOR.'manifest.json';

        try {
            if (is_link($build) || ! $this->readableFile($path) || @filesize($path) > self::MAX_MANIFEST_BYTES) {
                return false;
            }

            $root = realpath($build);
            $json = @file_get_contents($path, false, null, 0, self::MAX_MANIFEST_BYTES + 1);

            if ($root === false || $json === false || strlen($json) > self::MAX_MANIFEST_BYTES) {
                return false;
            }

            $manifest = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

            if (! is_array($manifest) || $manifest === [] || array_is_list($manifest)) {
                return false;
            }

            foreach (self::REQUIRED_ENTRIES as $entry) {
                if (($manifest[$entry]['isEntry'] ?? null) !== true) {
                    return false;
                }
            }

            foreach ($manifest as $key => $chunk) {
                if (! is_string($key) || ! is_array($chunk) || ! $this->validAsset($root, $chunk['file'] ?? null)) {
                    return false;
                }

                foreach (['css', 'assets'] as $field) {
                    if (! array_key_exists($field, $chunk)) {
                        continue;
                    }

                    if (! is_array($chunk[$field]) || ! array_is_list($chunk[$field])) {
                        return false;
                    }

                    foreach ($chunk[$field] as $asset) {
                        if (! $this->validAsset($root, $asset)) {
                            return false;
                        }
                    }
                }

                foreach (['imports', 'dynamicImports'] as $field) {
                    if (! array_key_exists($field, $chunk)) {
                        continue;
                    }

                    if (! is_array($chunk[$field]) || ! array_is_list($chunk[$field])) {
                        return false;
                    }

                    foreach ($chunk[$field] as $dependency) {
                        if (! is_string($dependency) || ! array_key_exists($dependency, $manifest)) {
                            return false;
                        }
                    }
                }
            }

            return true;
        } catch (Throwable) {
            // Manifest bytes, paths and parser diagnostics are not output.
            return false;
        }
    }

    private function validAsset(string $root, mixed $relative): bool
    {
        if (! is_string($relative) || strlen($relative) > 512
            || preg_match('~\A[A-Za-z0-9_.@-]+(?:/[A-Za-z0-9_.@-]+)*\z~', $relative) !== 1) {
            return false;
        }

        $path = $root;

        foreach (explode('/', $relative) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }

            $path .= DIRECTORY_SEPARATOR.$segment;

            if (is_link($path)) {
                return false;
            }
        }

        $resolved = realpath($path);

        return $resolved !== false
            && str_starts_with($resolved, $root.DIRECTORY_SEPARATOR)
            // Vite can legitimately emit an empty JavaScript entry when the
            // application has no remaining script content after bundling.
            && $this->readableFile($resolved, str_ends_with($relative, '.js') || str_ends_with($relative, '.mjs'));
    }
}
