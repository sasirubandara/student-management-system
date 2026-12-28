<?php

namespace App\Console;

use App\Services\ProductionQueueConfiguration;
use Illuminate\Queue\Console\WorkCommand;

class GuardedQueueWorkCommand extends WorkCommand
{
    public function handle()
    {
        $policy = $this->laravel->make(ProductionQueueConfiguration::class);

        if ($policy->isProduction()) {
            $violations = $policy->workerViolations(
                $this->argument('connection'),
                $this->option('queue'),
                $this->option('timeout'),
                $this->option('tries'),
            );

            if ($violations !== []) {
                $this->error('Production queue worker configuration check failed.');

                foreach ($violations as $label => $message) {
                    $this->line($label.': '.$message);
                }

                return self::FAILURE;
            }
        }

        return parent::handle();
    }
}
