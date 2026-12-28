<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\Artisan;

class ProductionPreflightFixture
{
    /**
     * Supply synthetic MySQL and shared cache profiles only for configuration
     * checks, while preserving SQLite and array cache for actual HTTP tests.
     */
    public static function withConfiguration(Closure $callback): mixed
    {
        $database = config('database');
        $cache = config('cache');

        config([
            ...ProductionDatabaseFixture::configuration(),
            ...ProductionCacheFixture::configuration(),
        ]);

        try {
            return $callback();
        } finally {
            config(['database' => $database, 'cache' => $cache]);
        }
    }

    public static function check(array $options = []): int
    {
        return self::withConfiguration(fn (): int => Artisan::call('security:check-production', $options));
    }
}
