<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;

class ProductionSchedulerConfiguration
{
    public function __construct(
        private readonly Repository $config,
        private readonly ProductionDatabaseConfiguration $database,
        private readonly ProductionCacheConfiguration $cache,
        private readonly ProductionQueueConfiguration $queue,
    ) {}

    public function isProduction(): bool
    {
        return $this->config->get('app.env') === 'production';
    }

    /**
     * Validate maintenance prerequisites without resolving their backends.
     *
     * @return array<string, string>
     */
    public function violations(): array
    {
        return [
            ...$this->database->violations(),
            ...$this->cache->violations(),
            ...$this->queue->violations(),
        ];
    }
}
