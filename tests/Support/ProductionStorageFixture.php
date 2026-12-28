<?php

namespace Tests\Support;

class ProductionStorageFixture
{
    public static function configuration(): array
    {
        return [
            'filesystems.default' => 'local',
            'filesystems.disks.local.serve' => false,
            'filesystems.disks.local.throw' => true,
        ];
    }
}
