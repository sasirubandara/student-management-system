<?php

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;
use App\Models\User;
use App\Services\Reports\ReportExportPath;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ProductionCacheFixture;
use Tests\Support\ProductionDatabaseFixture;
use Tests\Support\ProductionQueueFixture;

function productionMaintenanceEvent(string $command): Event
{
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, $command));

    expect($events)->toHaveCount(1);

    return $events->first();
}

function configureIsolatedSchedulerCache(): void
{
    config([
        ...ProductionCacheFixture::configuration(),
        'database.default' => 'sqlite',
    ]);
}

function configureSyntheticSchedulerProfile(): void
{
    config([
        'app.env' => 'production',
        ...ProductionDatabaseFixture::configuration(),
        ...ProductionCacheFixture::configuration(),
        ...ProductionQueueFixture::configuration(),
    ]);

    // Do not connect to synthetic MySQL or resolve a real production cache.
    app()->instance(CacheRepository::class, new Repository(new ArrayStore));
}

function schedulerExport(array $attributes = []): ReportExportRequest
{
    return ReportExportRequest::create([
        'requested_by' => User::query()->firstOrFail()->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
        ...$attributes,
    ]);
}

/**
 * Capture command exceptions as a failed assertion rather than allowing a
 * synthetic configuration marker to be reported by the native test runner.
 */
function schedulerCommandResult(string $command, array $arguments = []): array
{
    try {
        $status = Artisan::call($command, $arguments);

        return [$status, Artisan::output()];
    } catch (Throwable $exception) {
        return [null, $exception->getMessage()];
    }
}

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->freezeSecond();
});

afterEach(function (): void {
    config(['database.default' => 'sqlite']);
});

it('registers exactly one daily token pruning event with the existing retention contract', function (): void {
    $event = productionMaintenanceEvent('sanctum:prune-expired');

    expect($event->command)->toContain('sanctum:prune-expired --hours=24')
        ->and($event->expression)->toBe('0 0 * * *')
        ->and($event->runsInMaintenanceMode())->toBeFalse();
});

it('registers production report maintenance at staggered five-minute intervals using explicit execution', function (string $command, string $expression): void {
    $event = productionMaintenanceEvent($command);

    expect($event->command)->toContain($command.' --execute')
        ->and($event->expression)->toBe($expression)
        ->and($event->environments)->toBe(['production'])
        ->and($event->runInBackground)->toBeFalse()
        ->and($event->runsInMaintenanceMode())->toBeFalse();
})->with([
    'stale and expired report cleanup' => ['reports:cleanup-exports', '*/5 * * * *'],
    'pending report redispatch' => ['reports:redispatch-pending', '2-59/5 * * * *'],
]);

it('protects each scheduled maintenance command with a bounded overlap lease and one-server execution', function (string $command, int $minutes): void {
    $event = productionMaintenanceEvent($command);

    expect($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->expiresAt)->toBe($minutes)
        ->and($event->runInBackground)->toBeFalse();
})->with([
    'token pruning' => ['sanctum:prune-expired', 120],
    'report cleanup' => ['reports:cleanup-exports', 30],
    'report redispatch' => ['reports:redispatch-pending', 30],
]);

it('keeps distinct maintenance mutex identities stable and independent', function (): void {
    $names = collect(['sanctum:prune-expired', 'reports:cleanup-exports', 'reports:redispatch-pending'])
        ->map(fn (string $command): string => productionMaintenanceEvent($command)->mutexName());

    expect($names->unique())->toHaveCount(3);

    foreach (['sanctum:prune-expired', 'reports:cleanup-exports', 'reports:redispatch-pending'] as $index => $command) {
        expect(productionMaintenanceEvent($command)->mutexName())->toBe($names[$index]);
    }
});

it('skips overlapping maintenance without executing it and permits execution after lock release', function (string $command): void {
    configureIsolatedSchedulerCache();
    $event = productionMaintenanceEvent($command);
    $lock = Cache::store('database')->lock($event->mutexName(), 60);

    expect($lock->get())->toBeTrue();

    try {
        expect($event->filtersPass(app()))->toBeFalse();
    } finally {
        $lock->release();
    }

    expect($event->filtersPass(app()))->toBeTrue();
})->with(['sanctum:prune-expired', 'reports:cleanup-exports', 'reports:redispatch-pending']);

it('uses the database cache to prevent another scheduler from claiming the same due minute', function (string $command): void {
    configureIsolatedSchedulerCache();
    $schedule = app(Schedule::class);
    $event = productionMaintenanceEvent($command);
    $lock = Cache::store('database')->lock($event->mutexName().now()->format('Hi'), 3600);

    expect($event->onOneServer)->toBeTrue()
        ->and($lock->get())->toBeTrue();

    try {
        expect($schedule->serverShouldRun($event, now()))->toBeFalse();
    } finally {
        $lock->release();
    }
})->with(['sanctum:prune-expired', 'reports:cleanup-exports', 'reports:redispatch-pending']);

it('selects only the intended scheduled tasks at the staggered production due times', function (string $time, array $commands): void {
    app()->instance('env', 'production');
    config(['app.env' => 'production']);
    $this->travelTo(Carbon::parse('2026-12-28 '.$time, 'UTC'));

    $events = app(Schedule::class)->dueEvents(app());

    $due = collect(['sanctum:prune-expired', 'reports:cleanup-exports', 'reports:redispatch-pending'])
        ->filter(fn (string $command): bool => $events->contains(fn (Event $event): bool => str_contains((string) $event->command, $command)))
        ->values()->all();

    expect($due)->toBe($commands);
})->with([
    'midnight' => ['00:00:00', ['sanctum:prune-expired', 'reports:cleanup-exports']],
    'redispatch offset' => ['00:02:00', ['reports:redispatch-pending']],
    'next cleanup' => ['00:05:00', ['reports:cleanup-exports']],
    'not due' => ['00:03:00', []],
]);

it('restricts automatic report maintenance to the production environment', function (string $command): void {
    $event = productionMaintenanceEvent($command);

    expect($event->runsInEnvironment('production'))->toBeTrue()
        ->and($event->runsInEnvironment('local'))->toBeFalse()
        ->and($event->runsInEnvironment('testing'))->toBeFalse();
})->with(['reports:cleanup-exports', 'reports:redispatch-pending']);

it('rejects unsafe production scheduler configuration before inspecting due events', function (array $overrides, string $label): void {
    configureSyntheticSchedulerProfile();
    config($overrides);
    $calls = 0;
    $schedule = Mockery::mock(Schedule::class);
    $schedule->shouldReceive('dueEvents')->andReturnUsing(function () use (&$calls) {
        $calls++;

        return collect();
    });
    app()->instance(Schedule::class, $schedule);

    [$status, $output] = schedulerCommandResult('schedule:run');

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-scheduler-config-marker')
        ->not->toContain('synthetic-db-password-only!')
        ->and($calls)->toBe(0);
})->with([
    'nonshared cache' => [['cache.default' => 'array'], 'CACHE_STORE'],
    'unknown cache backend' => [['cache.default' => 'private-scheduler-config-marker'], 'CACHE_STORE'],
    'unverified cache namespace' => [['cache.prefix' => 'private-scheduler-config-marker@host'], 'CACHE_PREFIX'],
    'unverified MySQL connection' => [['database.connections.mysql.host' => 'private-scheduler-config-marker;port=1'], 'DB_HOST'],
    'inline report queue' => [['queue.default' => 'sync'], 'QUEUE_CONNECTION'],
    'unsafe reservation lease' => [['queue.connections.database.retry_after' => 60], 'DB_QUEUE_RETRY_AFTER'],
    'disabled transactional dispatch' => [['queue.connections.database.after_commit' => false], 'DB_QUEUE_AFTER_COMMIT'],
]);

it('allows a valid production scheduler invocation with no due events without contacting MySQL', function (): void {
    configureSyntheticSchedulerProfile();
    $schedule = Mockery::mock(Schedule::class);
    $schedule->shouldReceive('dueEvents')->once()->andReturn(collect());
    app()->instance(Schedule::class, $schedule);

    [$status, $output] = schedulerCommandResult('schedule:run');

    expect($status)->toBe(0)
        ->and($output)->toContain('No scheduled commands are ready to run')
        ->not->toContain('synthetic-db-password-only!');
});

it('preserves local scheduler execution with its existing isolated queue and cache configuration', function (): void {
    config(['app.env' => 'local', 'queue.default' => 'sync', 'cache.default' => 'array']);
    $schedule = Mockery::mock(Schedule::class);
    $schedule->shouldReceive('dueEvents')->once()->andReturn(collect());
    app()->instance(Schedule::class, $schedule);

    expect(Artisan::call('schedule:run'))->toBe(0);
});

it('propagates a failed production maintenance task as a nonzero scheduler exit without raw exception diagnostics', function (bool $throws): void {
    configureSyntheticSchedulerProfile();

    $reported = [];
    $handler = Mockery::mock(ExceptionHandler::class);
    $handler->shouldReceive('report')->andReturnUsing(function (Throwable $exception) use (&$reported): void {
        $reported[] = $exception->getMessage();
    });
    app()->instance(ExceptionHandler::class, $handler);

    $event = Mockery::mock(Event::class);
    $event->command = 'reports:cleanup-exports --execute';
    $event->shouldReceive('getSummaryForDisplay')->andReturn('reports:cleanup-exports --execute');
    $event->shouldReceive('filtersPass')->andReturnTrue();
    $event->shouldReceive('isRepeatable')->andReturnFalse();
    $event->shouldReceive('run')->once()->andReturnUsing(function () use ($event, $throws): void {
        $event->exitCode = 1;

        if ($throws) {
            throw new RuntimeException('private-scheduler-task-marker');
        }
    });

    $schedule = Mockery::mock(Schedule::class);
    $schedule->shouldReceive('dueEvents')->once()->andReturn(collect([$event]));
    app()->instance(Schedule::class, $schedule);

    [$status, $output] = schedulerCommandResult('schedule:run');

    expect($status)->toBe(1)
        ->and($output)->toContain('SCHEDULER_TASK_FAILED')
        ->not->toContain('private-scheduler-task-marker')
        ->and(implode(' ', $reported))->not->toContain('private-scheduler-task-marker');
})->with(['nonzero command exit' => [false], 'exception escaping maintenance task' => [true]]);

it('retains the exact stale, expired and active report boundaries during dry runs and repeated cleanup', function (): void {
    Storage::fake('local');
    $stale = schedulerExport(['status' => ReportExportRequest::STATUS_PROCESSING, 'started_at' => now()->subMinutes(30)]);
    $active = schedulerExport(['status' => ReportExportRequest::STATUS_PROCESSING, 'started_at' => now()->subMinutes(30)->addSecond()]);
    $expired = schedulerExport(['status' => ReportExportRequest::STATUS_COMPLETED, 'expires_at' => now()]);
    $valid = schedulerExport(['status' => ReportExportRequest::STATUS_COMPLETED, 'expires_at' => now()->addSecond()]);
    $pending = schedulerExport(['status' => ReportExportRequest::STATUS_PENDING]);

    $stalePath = ReportExportPath::file($stale->uuid, (string) Str::uuid(), $stale->format);
    $expiredPath = ReportExportPath::file($expired->uuid, (string) Str::uuid(), $expired->format);
    $activePath = ReportExportPath::file($active->uuid, (string) Str::uuid(), $active->format);
    $validPath = ReportExportPath::file($valid->uuid, (string) Str::uuid(), $valid->format);

    foreach ([$stalePath, $expiredPath, $activePath, $validPath, 'unrelated-private.txt'] as $path) {
        Storage::disk('local')->put($path, 'synthetic');
    }

    $this->artisan('reports:cleanup-exports')->assertSuccessful();
    expect($stale->fresh()->status)->toBe(ReportExportRequest::STATUS_PROCESSING)
        ->and($expired->fresh()->status)->toBe(ReportExportRequest::STATUS_COMPLETED);
    Storage::disk('local')->assertExists([$stalePath, $expiredPath, $activePath, $validPath]);

    foreach ([1, 2] as $run) {
        $this->artisan('reports:cleanup-exports', ['--execute' => true])->assertSuccessful();

        expect($stale->fresh()->status)->toBe(ReportExportRequest::STATUS_FAILED)
            ->and($stale->fresh()->failure_message)->toBe('Report generation failed.')
            ->and($expired->fresh()->status)->toBe(ReportExportRequest::STATUS_EXPIRED)
            ->and($active->fresh()->status)->toBe(ReportExportRequest::STATUS_PROCESSING)
            ->and($valid->fresh()->status)->toBe(ReportExportRequest::STATUS_COMPLETED)
            ->and($pending->fresh()->status)->toBe(ReportExportRequest::STATUS_PENDING);

        Storage::disk('local')->assertMissing([$stalePath, $expiredPath]);
        Storage::disk('local')->assertExists([$activePath, $validPath, 'unrelated-private.txt']);
    }
});

it('keeps pending redispatch dry runs side-effect free and preserves eligibility boundaries', function (): void {
    Queue::fake();
    config(['queue.default' => 'database']);

    $old = schedulerExport();
    $old->forceFill(['created_at' => now()->subMinutes(10)])->save();
    $recent = schedulerExport();
    $recent->forceFill(['created_at' => now()->subMinutes(10)->addSecond()])->save();
    $processing = schedulerExport(['status' => ReportExportRequest::STATUS_PROCESSING]);
    $processing->forceFill(['created_at' => now()->subHour()])->save();

    $this->artisan('reports:redispatch-pending')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->artisan('reports:redispatch-pending', ['--execute' => true])->assertSuccessful();
    Queue::assertPushed(GenerateReportExport::class, 1);
    Queue::assertPushed(GenerateReportExport::class, fn (GenerateReportExport $job): bool => $job->exportRequestId === $old->id && $job->queue === 'report-exports');
    expect($old->fresh()->status)->toBe(ReportExportRequest::STATUS_PENDING)
        ->and($recent->fresh()->status)->toBe(ReportExportRequest::STATUS_PENDING)
        ->and($processing->fresh()->status)->toBe(ReportExportRequest::STATUS_PROCESSING);
});

it('does not enqueue duplicate report jobs across repeated maintenance runs while a job is still pending', function (): void {
    configureIsolatedSchedulerCache();
    config([
        'queue.default' => 'database',
        'queue.connections.database.connection' => 'sqlite',
        'queue.connections.database.after_commit' => true,
    ]);
    $pending = schedulerExport();
    $pending->forceFill(['created_at' => now()->subMinutes(15)])->save();

    $this->artisan('reports:redispatch-pending', ['--execute' => true])->assertSuccessful();
    expect(DB::table('jobs')->where('queue', 'report-exports')->count())->toBe(1);

    $this->travel(5)->minutes();
    $this->artisan('reports:redispatch-pending', ['--execute' => true])->assertSuccessful();

    expect(DB::table('jobs')->where('queue', 'report-exports')->count())->toBe(1)
        ->and($pending->fresh()->status)->toBe(ReportExportRequest::STATUS_PENDING);
});

it('does not redispatch an old pending report that already has a queued generation job', function (): void {
    configureIsolatedSchedulerCache();
    config([
        'queue.default' => 'database',
        'queue.connections.database.connection' => 'sqlite',
        'queue.connections.database.after_commit' => true,
    ]);
    $pending = schedulerExport();
    $pending->forceFill(['created_at' => now()->subMinutes(15)])->save();

    GenerateReportExport::dispatch($pending->id);
    expect(DB::table('jobs')->where('queue', 'report-exports')->count())->toBe(1);

    $this->artisan('reports:redispatch-pending', ['--execute' => true])->assertSuccessful();

    expect(DB::table('jobs')->where('queue', 'report-exports')->count())->toBe(1);
});

it('advances a bounded redispatch batch instead of repeatedly selecting already queued requests', function (): void {
    configureIsolatedSchedulerCache();
    config([
        'queue.default' => 'database',
        'queue.connections.database.connection' => 'sqlite',
        'queue.connections.database.after_commit' => true,
    ]);

    foreach (range(1, 105) as $index) {
        $pending = schedulerExport();
        $pending->forceFill(['created_at' => now()->subMinutes(15)])->save();
    }

    $this->artisan('reports:redispatch-pending', ['--execute' => true])->assertSuccessful();
    expect(DB::table('jobs')->where('queue', 'report-exports')->count())->toBe(100);

    $this->travel(5)->minutes();
    $this->artisan('reports:redispatch-pending', ['--execute' => true])->assertSuccessful();

    expect(DB::table('jobs')->where('queue', 'report-exports')->count())->toBe(105);
});

it('fails closed on unsafe production redispatch settings without starting report generation', function (array $overrides, string $label): void {
    Queue::fake();
    config([
        'app.env' => 'production',
        ...ProductionQueueFixture::configuration(),
        ...$overrides,
    ]);

    $pending = schedulerExport();
    $pending->forceFill(['created_at' => now()->subMinutes(15)])->save();

    [$status, $output] = schedulerCommandResult('reports:redispatch-pending', ['--execute' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-recovery-config-marker');
    Queue::assertNothingPushed();
    expect($pending->fresh()->status)->toBe(ReportExportRequest::STATUS_PENDING);
})->with([
    'database alias pointing to synchronous driver' => [['queue.connections.database.driver' => 'sync'], 'QUEUE_CONNECTION'],
    'invalid queue database' => [['queue.connections.database.connection' => 'private-recovery-config-marker'], 'DB_QUEUE_CONNECTION'],
    'invalid migration table' => [['queue.connections.database.table' => 'private-recovery-config-marker'], 'DB_QUEUE_TABLE'],
    'unsafe retry lease' => [['queue.connections.database.retry_after' => 60], 'DB_QUEUE_RETRY_AFTER'],
    'disabled after-commit dispatch' => [['queue.connections.database.after_commit' => false], 'DB_QUEUE_AFTER_COMMIT'],
]);

it('returns confidential failure diagnostics when the recovery database scan fails', function (string $command, bool $execute): void {
    configureIsolatedSchedulerCache();
    config(['app.env' => 'production', ...ProductionQueueFixture::configuration()]);
    Queue::fake();
    Storage::fake('local');

    DB::listen(function ($query): void {
        if (str_contains(strtolower($query->sql), 'report_export_requests')) {
            throw new RuntimeException('private-recovery-scan-marker');
        }
    });

    [$status, $output] = schedulerCommandResult($command, ['--execute' => $execute]);

    expect($status)->toBe(1)
        ->and($output)->toContain('REPORT_RECOVERY_FAILED')
        ->not->toContain('private-recovery-scan-marker');
    Queue::assertNothingPushed();
})->with([
    'cleanup dry run' => ['reports:cleanup-exports', false],
    'cleanup execution' => ['reports:cleanup-exports', true],
    'redispatch dry run' => ['reports:redispatch-pending', false],
    'redispatch execution' => ['reports:redispatch-pending', true],
]);
