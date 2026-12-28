<?php

namespace App\Services\Reports;

use Closure;
use Illuminate\Support\Facades\Cache;

class ReportMaintenanceCoordinator
{
    public const LOCK_KEY = 'reports:maintenance:recovery';

    public const LOCK_SECONDS = 1800;

    /**
     * Serialize mutating maintenance operations with an owner-aware lease.
     * A null result means another invocation holds the lock.
     */
    public function run(Closure $operation): ?int
    {
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }
}
