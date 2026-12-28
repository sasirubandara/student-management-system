<?php

namespace Tests\Support;

class ProductionCacheFixture
{
    public static function configuration(): array
    {
        return [
            'cache.default' => 'database',
            'cache.limiter' => null,
            'cache.prefix' => 'sms-prod-campus-a:',
            'cache.serializable_classes' => false,
            'cache.stores.database' => [
                'driver' => 'database',
                'connection' => null,
                'table' => 'cache',
                'lock_connection' => null,
                'lock_table' => null,
            ],
        ];
    }
}
