<?php

namespace App\Console\Commands;

use App\Services\Operations\OperationalMonitor;
use App\Services\Operations\OperationalSignals;
use Illuminate\Console\Command;
use Throwable;

class CheckOperationalHealth extends Command
{
    protected $signature = 'operations:check {--json : Return fixed machine-readable status}';

    protected $description = 'Probe operational health and publish a short-lived confidential status snapshot';

    public function handle(OperationalMonitor $monitor, OperationalSignals $signals): int
    {
        if (! $signals->enabled()) {
            $this->line($this->option('json') ? '{"status":"disabled"}' : 'Operational monitoring is disabled.');

            return self::FAILURE;
        }

        try {
            $checks = $monitor->checks();
            $published = $signals->publish($checks);
            $signals->alert($checks);
            $healthy = $published && $signals->healthy($checks);

            $result = [
                'status' => $healthy ? 'healthy' : 'degraded',
                'published' => $published,
                'checks' => $checks,
            ];

            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            } else {
                $this->line('Operational health: '.$result['status']);

                foreach ($checks as $name => $state) {
                    $this->line($name.': '.$state);
                }

                if (! $published) {
                    $this->error('Operational status snapshot unavailable.');
                }
            }

            return $healthy ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->line($this->option('json') ? '{"status":"unavailable"}' : 'Operational health check unavailable.');

            return self::FAILURE;
        }
    }
}
