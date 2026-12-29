<?php

namespace App\Console;

use App\Services\Operations\OperationalSignals;
use App\Services\ProductionSchedulerConfiguration;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\ScheduledTaskSkipReason;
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

        if ($policy->isProduction() === false) {
            $status = parent::execute($input, $output);

            return $this->recordSuccessfulRun($status);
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

        return $this->recordSuccessfulRun($this->taskFailed ? self::FAILURE : $status);
    }

    private function recordSuccessfulRun(int $status): int
    {
        if ($status === self::SUCCESS && config('operations.enabled') === true) {
            try {
                $this->laravel->make(OperationalSignals::class)->record('scheduler');
            } catch (Throwable) {
                // Monitoring storage must not change the scheduler exit status.
            }
        }

        return $status;
    }

    protected function runSingleServerEvent($event)
    {
        if ($this->laravel->make(ProductionSchedulerConfiguration::class)->isProduction() === false) {
            parent::runSingleServerEvent($event);

            return;
        }

        if ($this->schedule->serverShouldRun($event, $this->startedAt)) {
            $this->runEvent($event);

            return;
        }

        $this->dispatcher->dispatch(new ScheduledTaskSkipped($event, ScheduledTaskSkipReason::RanOnAnotherServer));
        $this->info('Scheduled task already claimed: '.$this->taskName($event));
    }

    protected function runEvent($event)
    {
        if ($this->laravel->make(ProductionSchedulerConfiguration::class)->isProduction() === false) {
            parent::runEvent($event);

            return;
        }

        $task = $this->taskName($event);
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
        // Neither a failing event listener nor an unavailable log transport
        // may expose the original exception or prevent later due tasks.
        try {
            $this->dispatcher->dispatch(new ScheduledTaskFailed(
                $event,
                new RuntimeException('Production scheduled task failed.'),
                round(microtime(true) - $start, 2),
            ));
        } catch (Throwable) {
            $this->error('SCHEDULER_DIAGNOSTICS: Scheduled task failure notification unavailable.');
        }

        try {
            Log::error('Production scheduled task failed.', ['task' => $task]);
        } catch (Throwable) {
            $this->error('SCHEDULER_DIAGNOSTICS: Scheduled task failure logging unavailable.');
        }
    }

    private function taskName($event): string
    {
        foreach (['sanctum:prune-expired', 'reports:cleanup-exports', 'reports:redispatch-pending'] as $name) {
            if (str_contains((string) $event->command, $name)) {
                return $name;
            }
        }

        return 'scheduled task';
    }
}
