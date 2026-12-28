<?php

namespace App\Console;

use App\Services\ProductionCacheConfiguration;
use App\Services\ProductionDatabaseConfiguration;
use App\Services\ProductionQueueConfiguration;
use App\Services\ProductionQueueWorkerRuntime;
use Illuminate\Console\Command;
use Illuminate\Queue\Console\WorkCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'queue:work')]
class GuardedQueueWorkCommand extends WorkCommand
{
    public function __construct()
    {
        // Initialize the inherited native signature without resolving its
        // worker or cache. Those dependencies are assigned after validation.
        Command::__construct();
    }

    public function handle()
    {
        $policy = $this->laravel->make(ProductionQueueConfiguration::class);

        if (! $policy->isProduction()) {
            $this->resolveWorkerDependencies();

            return parent::handle();
        }

        $violations = [
            ...$policy->workerViolations(
                $this->argument('connection'),
                $this->option('queue'),
                $this->option('timeout'),
                $this->option('tries'),
            ),
            ...$this->laravel->make(ProductionDatabaseConfiguration::class)->violations(),
            ...$this->laravel->make(ProductionCacheConfiguration::class)->violations(),
        ];

        // The native one-shot path does not register the daemon timeout alarm.
        if ($this->option('once')) {
            $violations['QUEUE_WORKER_MODE'] = 'Use the timeout-capable daemon; use --max-jobs=1 --stop-when-empty for a bounded run.';
        }

        if ($this->hasOption('json') && $this->option('json')) {
            $violations['QUEUE_WORKER_OUTPUT'] = 'Use standard worker output to avoid exposing exception messages in JSON.';
        }

        if (! $this->laravel->make(ProductionQueueWorkerRuntime::class)->supportsTimeouts()) {
            $violations['QUEUE_WORKER_SIGNALS'] = 'Use a worker PHP runtime with PCNTL timeout signal support.';
        }

        if ($violations !== []) {
            return $this->reject($violations);
        }

        try {
            $this->resolveWorkerDependencies();

            return parent::handle();
        } catch (Throwable) {
            // Do not print or report the escaping exception, which can contain
            // connection settings or job details. Preserve a failed exit status.
            return $this->reject([
                'QUEUE_WORKER_STARTUP' => 'The queue worker could not start or continue; verify its database and cache availability.',
            ]);
        }
    }

    private function resolveWorkerDependencies(): void
    {
        $this->worker = $this->laravel->make('queue.worker');
        $this->cache = $this->laravel->make('cache.store');
    }

    /**
     * @param  array<string, string>  $violations
     */
    private function reject(array $violations): int
    {
        $this->error('Production queue worker configuration or runtime check failed.');

        foreach ($violations as $label => $message) {
            $this->line($label.': '.$message);
        }

        return self::FAILURE;
    }
}
