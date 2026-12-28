<?php

namespace Tests\Support;

class ProductionDatabaseFixture
{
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
}
