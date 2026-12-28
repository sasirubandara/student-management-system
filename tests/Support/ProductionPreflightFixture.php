<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\Artisan;

class ProductionPreflightFixture
{
    /**
     * Supply synthetic MySQL, shared cache and queue profiles only for configuration
     * checks, while preserving SQLite and array cache for actual HTTP tests.
     */
    public static function withConfiguration(Closure $callback): mixed
    {
        $database = config('database');
        $cache = config('cache');
        $queue = config('queue');

        config([
            ...ProductionDatabaseFixture::configuration(),
            ...ProductionCacheFixture::configuration(),
            ...ProductionQueueFixture::configuration(),
        ]);

        try {
            return $callback();
        } finally {
            config(['database' => $database, 'cache' => $cache, 'queue' => $queue]);
        }
    }

    public static function check(array $options = []): int
    {
        return self::withConfiguration(fn (): int => Artisan::call('security:check-production', $options));
    }
}
