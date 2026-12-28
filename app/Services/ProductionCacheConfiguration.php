<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;

class ProductionCacheConfiguration
{
    public function __construct(private readonly Repository $config) {}

    /**
     * Validate resolved settings without creating a cache store, acquiring a
     * lock or resolving a database connection. Return fixed diagnostics only.
     *
     * @return array<string, string>
     */
    public function violations(): array
    {
        $violations = [];
        $store = $this->config->get('cache.stores.database');
        $databaseStore = is_array($store) ? $store : [];

        if ($this->config->get('cache.default') !== 'database'
            || ! is_array($store) || ($store['driver'] ?? null) !== 'database') {
            $violations['CACHE_STORE'] = 'Use the supported shared database cache store in production.';
        }

        if (! in_array($this->config->get('cache.limiter'), [null, 'database'], true)) {
            $violations['CACHE_LIMITER'] = 'Use the validated shared database cache for authentication rate limiting.';
        }

        if (! $this->validPrefix($this->config->get('cache.prefix')) || array_key_exists('prefix', $databaseStore)) {
            $violations['CACHE_PREFIX'] = 'Configure one explicit deployment cache namespace of 3 to 64 lowercase ASCII characters ending with a separator, without store-level overrides.';
        }

        if ($this->config->get('cache.serializable_classes') !== false || array_key_exists('serializable_classes', $databaseStore)) {
            $violations['CACHE_SERIALIZABLE_CLASSES'] = 'Explicitly disable cached object deserialization without store-level overrides.';
        }

        if (array_key_exists('lock_timeout', $databaseStore) || array_key_exists('lock_lottery', $databaseStore)) {
            $violations['DB_CACHE_LOCK_POLICY'] = 'Keep the verified database cache lock duration and cleanup defaults.';
        }

        if (is_array($store)) {
            if (! in_array($store['connection'] ?? null, [null, 'mysql'], true)) {
                $violations['DB_CACHE_CONNECTION'] = 'Use the validated production MySQL connection for cache data.';
            }

            if (! in_array($store['lock_connection'] ?? null, [null, 'mysql'], true)) {
                $violations['DB_CACHE_LOCK_CONNECTION'] = 'Use the validated production MySQL connection for cache locks.';
            }

            if (($store['table'] ?? null) !== 'cache') {
                $violations['DB_CACHE_TABLE'] = 'Use the application cache migration table.';
            }

            if (! in_array($store['lock_table'] ?? null, [null, 'cache_locks'], true)) {
                $violations['DB_CACHE_LOCK_TABLE'] = 'Use the application cache lock migration table.';
            }
        }

        return $violations;
    }

    private function validPrefix(mixed $prefix): bool
    {
        return is_string($prefix)
            && strlen($prefix) >= 3
            && strlen($prefix) <= 64
            && preg_match('/\A[a-z0-9]+(?:[-_][a-z0-9]+)*[-_:]\z/', $prefix) === 1;
    }
}
