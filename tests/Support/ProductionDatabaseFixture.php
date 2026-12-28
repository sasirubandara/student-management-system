<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\Artisan;

class ProductionDatabaseFixture
{
    /**
     * Supply a synthetic MySQL profile only for configuration-only checks.
     * Keep the actual feature test transaction and HTTP lifecycle on SQLite.
     */
    public static function withConfiguration(Closure $callback): mixed
    {
        $database = config('database');

        config(self::configuration());

        try {
            return $callback();
        } finally {
            config(['database' => $database]);
        }
    }

    public static function configuration(): array
    {
        return [
            'database.default' => 'mysql',
            'database.connections.mysql' => [
                'driver' => 'mysql',
                'url' => null,
                'host' => '127.0.0.1',
                'port' => '3306',
                'database' => 'student_management',
                'username' => 'sms_application',
                'password' => 'synthetic-db-password-only!',
                'unix_socket' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'prefix_indexes' => true,
                'strict' => true,
                'engine' => 'InnoDB',
                'options' => [],
            ],
        ];
    }

    public static function check(array $options = []): int
    {
        return self::withConfiguration(fn (): int => Artisan::call('security:check-production', $options));
    }
}
