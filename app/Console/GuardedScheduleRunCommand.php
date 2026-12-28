<?php

namespace App\Console;

use App\Services\ProductionSchedulerConfiguration;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'schedule:run')]
class GuardedScheduleRunCommand extends ScheduleRunCommand
{
    private bool $taskFailed = false;

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $policy = $this->laravel->make(ProductionSchedulerConfiguration::class);

        if (! $policy->isProduction()) {
            return parent::execute($input, $output);
        }

        $this->taskFailed = false;
        $this->eventsRan = false;
        $this->startedAt = now();
        $violations = $policy->violations();

        if ($violations !== []) {
            $this->error('Production scheduler configuration check failed.');

            foreach ($violations as $label => $message) {
                $this->line($label.': '.$message);
            }

            return self::FAILURE;
        }

        try {
            $status = parent::execute($input, $output);
        } catch (Throwable) {
            $this->error('SCHEDULER_RUNTIME: The scheduler could not complete; verify its database and cache availability.');

            return self::FAILURE;
        }

        return $this->taskFailed ? self::FAILURE : $status;
    }

    protected function runEvent($event)
    {
        if (! $this->laravel->make(ProductionSchedulerConfiguration::class)->isProduction()) {
            parent::runEvent($event);

            return;
        }

        // Only fixed task names are used in diagnostics. Command arguments and
        // escaping exceptions may contain confidential configuration values.
        $task = 'scheduled task';

        foreach (['sanctum:prune-expired', 'reports:cleanup-exports', 'reports:redispatch-pending'] as $name) {
            if (str_contains((string) $event->command, $name)) {
                $task = $name;
                break;
            }
        }

        $start = microtime(true);

        try {
            $this->dispatcher->dispatch(new ScheduledTaskStarting($event));
            $event->run($this->laravel);
            $this->dispatcher->dispatch(new ScheduledTaskFinished($event, round(microtime(true) - $start, 2)));

            if ($event->skippedBecauseOverlapping) {
                return;
            }

            if ($event->exitCode === 0) {
                $this->info('Scheduled task completed: '.$task);

                return;
            }
        } catch (Throwable) {
            // Report only a newly constructed, fixed failure below.
        }

        $this->taskFailed = true;
        $this->error('SCHEDULER_TASK_FAILED: '.$task);
        $this->dispatcher->dispatch(new ScheduledTaskFailed(
            $event,
            new RuntimeException('Production scheduled task failed.'),
            round(microtime(true) - $start, 2),
        ));
        Log::error('Production scheduled task failed.', ['task' => $task]);
    }
}
