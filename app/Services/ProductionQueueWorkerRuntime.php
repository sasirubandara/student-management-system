<?php

namespace App\Services;

class ProductionQueueWorkerRuntime
{
    public function supportsTimeouts(): bool
    {
        return extension_loaded('pcntl')
            && function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_alarm');
    }
}
