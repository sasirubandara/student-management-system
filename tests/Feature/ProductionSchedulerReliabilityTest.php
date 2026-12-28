<?php

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;
use App\Models\User;
use App\Services\ProductionDatabaseConfiguration;
use App\Services\Reports\ReportExportPath;
use App\Services\Reports\ReportExportQueueIndex;
use App\Services\Reports\ReportExportQueuePayload;
use App\Services\Reports\ReportMaintenanceCoordinator;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ProductionCacheFixture;
use Tests\Support\ProductionDatabaseFixture;
use Tests\Support\ProductionQueueFixture;
use Tests\Support\ProductionStorageFixture;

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
    config(['app.env' => 'production', ...ProductionQueueFixture::configuration(), ...ProductionStorageFixture::configuration()]);
    // Simulate a verified database profile while exercising the isolated SQLite scan.
    test()->mock(ProductionDatabaseConfiguration::class, fn ($mock) => $mock->shouldReceive('violations')->andReturn([]));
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

function configureIsolatedRecoveryQueue(): void
{
    configureIsolatedSchedulerCache();
    config([
        'queue.default' => 'database',
        'queue.connections.database.connection' => 'sqlite',
        'queue.connections.database.after_commit' => true,
    ]);
    app()->instance(CacheRepository::class, Cache::store('database'));
}

function oldPendingSchedulerExport(): ReportExportRequest
{
    $export = schedulerExport();
    $export->forceFill(['created_at' => now()->subMinutes(15)])->save();

    return $export;
}

it('coordinates manual cleanup and redispatch through the same owner-aware maintenance lease', function (): void {
    configureIsolatedRecoveryQueue();
    Storage::fake('local');
    $pending = oldPendingSchedulerExport();
    $stale = schedulerExport(['status' => ReportExportRequest::STATUS_PROCESSING, 'started_at' => now()->subHour()]);
    $lock = Cache::store('database')->lock(ReportMaintenanceCoordinator::LOCK_KEY, ReportMaintenanceCoordinator::LOCK_SECONDS);

    expect($lock->get())->toBeTrue();

    try {
        foreach (['reports:cleanup-exports', 'reports:redispatch-pending'] as $command) {
            expect(Artisan::call($command, ['--execute' => true]))->toBe(0)
                ->and(Artisan::output())->toContain('Report maintenance is already running.');
            expect(Artisan::call($command))->toBe(0)
                ->and(Artisan::output())->toContain('Dry run');
        }

        expect($stale->fresh()->status)->toBe(ReportExportRequest::STATUS_PROCESSING)
            ->and($pending->fresh()->status)->toBe(ReportExportRequest::STATUS_PENDING)
            ->and(DB::table('jobs')->count())->toBe(0);
    } finally {
        $lock->release();
    }

    $this->artisan('reports:cleanup-exports', ['--execute' => true])->assertSuccessful();
    $this->artisan('reports:redispatch-pending', ['--execute' => true])->assertSuccessful();

    expect($stale->fresh()->status)->toBe(ReportExportRequest::STATUS_FAILED)
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('releases the maintenance lease after an escaping operation failure', function (): void {
    configureIsolatedRecoveryQueue();
    $coordinator = app(ReportMaintenanceCoordinator::class);

    expect(fn () => $coordinator->run(fn () => throw new RuntimeException('synthetic failure')))
        ->toThrow(RuntimeException::class);

    expect($coordinator->run(fn (): int => 0))->toBe(0);
});

it('does not release a replacement maintenance owner after the original lease expires', function (): void {
    configureIsolatedRecoveryQueue();
    $coordinator = app(ReportMaintenanceCoordinator::class);
    $replacement = null;

    expect($coordinator->run(function () use (&$replacement): int {
        $this->travel(ReportMaintenanceCoordinator::LOCK_SECONDS + 1)->seconds();
        $replacement = Cache::store('database')->lock(ReportMaintenanceCoordinator::LOCK_KEY, 60);
        expect($replacement->get())->toBeTrue();

        return 0;
    }))->toBe(0);

    try {
        expect($coordinator->run(fn (): int => 0))->toBeNull();
    } finally {
        $replacement?->release();
    }

    expect($coordinator->run(fn (): int => 0))->toBe(0);
});

it('rejects unsafe production manual maintenance prerequisites without touching the database', function (string $command, array $overrides, string $label): void {
    configureSyntheticSchedulerProfile();
    config($overrides);
    $connections = DB::getConnections();

    [$status, $output] = schedulerCommandResult($command, ['--execute' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-maintenance-marker')
        ->and(DB::getConnections())->toBe($connections);
})->with([
    'cleanup database' => ['reports:cleanup-exports', ['database.connections.mysql.host' => 'private-maintenance-marker;port=1'], 'DB_HOST'],
    'cleanup cache' => ['reports:cleanup-exports', ['cache.default' => 'private-maintenance-marker'], 'CACHE_STORE'],
    'redispatch database' => ['reports:redispatch-pending', ['database.connections.mysql.host' => 'private-maintenance-marker;port=1'], 'DB_HOST'],
    'redispatch cache' => ['reports:redispatch-pending', ['cache.default' => 'private-maintenance-marker'], 'CACHE_STORE'],
]);

it('writes only the internal identity metadata and recognizes the exact serialized report job', function (): void {
    configureIsolatedRecoveryQueue();
    $pending = oldPendingSchedulerExport();

    GenerateReportExport::dispatch($pending->id);
    $row = DB::table('jobs')->sole();
    $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);

    expect($payload['report_export_request_id'])->toBe($pending->id)
        ->and(ReportExportQueuePayload::requestId($row->payload))->toBe($pending->id);

    unset($payload['report_export_request_id']);
    expect(ReportExportQueuePayload::requestId(json_encode($payload, JSON_THROW_ON_ERROR)))->toBe($pending->id);

    expect(ReportExportQueuePayload::requestId('{"data":{"commandName":"OtherJob"}}'))->toBeNull();
});

it('rejects malformed or inconsistent report queue identities without deserializing job content', function (string $variant): void {
    $payload = [
        'data' => [
            'commandName' => GenerateReportExport::class,
            'command' => serialize(new GenerateReportExport(123)),
        ],
        'report_export_request_id' => 123,
    ];

    switch ($variant) {
        case 'mismatch':
            $payload['report_export_request_id'] = 456;
            break;
        case 'string':
            $payload['report_export_request_id'] = '123';
            break;
        case 'zero':
            $payload['report_export_request_id'] = 0;
            break;
        case 'unrelated metadata':
            $payload['data']['commandName'] = 'OtherJob';
            break;
        case 'wrong serialized class':
            $payload['data']['command'] = 'O:8:"OtherJob":1:{s:15:"exportRequestId";i:123;}';
            break;
        case 'duplicate property':
            $payload['data']['command'] = 'O:29:"App\\Jobs\\GenerateReportExport":2:{s:15:"exportRequestId";i:123;s:15:"exportRequestId";i:456;}';
            break;
        case 'overflow':
            unset($payload['report_export_request_id']);
            $payload['data']['command'] = 'O:29:"App\\Jobs\\GenerateReportExport":1:{s:15:"exportRequestId";i:99999999999999999999999999;}';
            break;
        case 'unreadable':
            $payload['data']['command'] = 'private-payload-marker';
            break;
    }

    expect(fn () => ReportExportQueuePayload::requestId(json_encode($payload, JSON_THROW_ON_ERROR)))
        ->toThrow(RuntimeException::class);
})->with(['mismatch', 'string', 'zero', 'unrelated metadata', 'wrong serialized class', 'duplicate property', 'overflow', 'unreadable']);

it('fails closed for a malformed outstanding payload and releases the maintenance lock for a retry', function (): void {
    configureIsolatedRecoveryQueue();
    $pending = oldPendingSchedulerExport();
    $row = DB::table('jobs')->insertGetId([
        'queue' => 'report-exports',
        'payload' => 'private-payload-marker',
        'attempts' => 0,
        'available_at' => now()->timestamp,
        'created_at' => now()->timestamp,
    ]);

    [$status, $output] = schedulerCommandResult('reports:redispatch-pending', ['--execute' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain('REPORT_RECOVERY_FAILED')
        ->not->toContain('private-payload-marker')
        ->and(DB::table('jobs')->count())->toBe(1);

    DB::table('jobs')->where('id', $row)->delete();
    $this->artisan('reports:redispatch-pending', ['--execute' => true])->assertSuccessful();

    expect(DB::table('jobs')->count())->toBe(1)
        ->and($pending->fresh()->status)->toBe(ReportExportRequest::STATUS_PENDING);
});

it('preserves legacy reserved jobs after the unique dispatch lease expires', function (): void {
    configureIsolatedRecoveryQueue();
    $pending = oldPendingSchedulerExport();
    GenerateReportExport::dispatch($pending->id);
    $row = DB::table('jobs')->sole();
    $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
    unset($payload['report_export_request_id']);

    DB::table('jobs')->where('id', $row->id)->update([
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        'reserved_at' => now()->timestamp,
    ]);

    $this->travel(11)->minutes();
    $this->artisan('reports:redispatch-pending', ['--execute' => true])->assertSuccessful();

    expect(DB::table('jobs')->count())->toBe(1);
});

it('refreshes the queue index as new report jobs are reserved or queued', function (): void {
    configureIsolatedRecoveryQueue();
    $first = oldPendingSchedulerExport();
    $second = oldPendingSchedulerExport();
    GenerateReportExport::dispatch($first->id);

    $index = new ReportExportQueueIndex;
    $index->refresh();
    expect($index->contains($first->id))->toBeTrue()
        ->and($index->contains($second->id))->toBeFalse();

    GenerateReportExport::dispatch($second->id);
    $index->refresh();

    expect($index->contains($first->id))->toBeTrue()
        ->and($index->contains($second->id))->toBeTrue();
});

it('skips a report job added after the recovery queue snapshot but before candidate dispatch', function (): void {
    configureIsolatedRecoveryQueue();
    $pending = oldPendingSchedulerExport();
    $inserted = false;

    DB::listen(function ($query) use ($pending, &$inserted): void {
        if (! $inserted && str_contains(strtolower($query->sql), 'select') && str_contains($query->sql, 'report_export_requests')) {
            $inserted = true;
            Queue::connection('database')->push(new GenerateReportExport($pending->id), '', 'report-exports');
        }
    });

    $this->artisan('reports:redispatch-pending', ['--execute' => true])->assertSuccessful();
    expect($inserted)->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('never lets an ownerless legacy job or an expired owner release a successor unique lock', function (bool $legacy): void {
    configureIsolatedRecoveryQueue();
    $unique = new UniqueLock(Cache::store('database'));
    $old = new GenerateReportExport(123);

    if (! $legacy) {
        expect($unique->acquire($old))->toBeTrue();
        $this->travel(601)->seconds();
    }

    $restored = unserialize(serialize($old));
    $replacement = new GenerateReportExport(123);
    expect($unique->acquire($replacement))->toBeTrue();

    try {
        $unique->release($restored);
        expect($unique->acquire(new GenerateReportExport(123)))->toBeFalse();
    } finally {
        $unique->release($replacement);
    }

    expect($unique->acquire(new GenerateReportExport(123)))->toBeTrue();
})->with(['legacy without owner' => [true], 'expired recorded owner' => [false]]);

it('releases a rolled-back native report dispatch lock and permits a later dispatch', function (): void {
    configureIsolatedRecoveryQueue();
    $pending = oldPendingSchedulerExport();
    DB::beginTransaction();

    try {
        GenerateReportExport::dispatch($pending->id)->afterCommit();
        expect(DB::table('jobs')->count())->toBe(0);
    } finally {
        DB::rollBack();
    }

    expect(DB::table('jobs')->count())->toBe(0);
    GenerateReportExport::dispatch($pending->id)->afterCommit();

    expect(DB::table('jobs')->count())->toBe(1);
});

it('keeps single-server skip diagnostics confidential even when a task summary contains private arguments', function (): void {
    configureSyntheticSchedulerProfile();
    $event = Mockery::mock(Event::class);
    $event->command = 'unknown private-scheduler-summary-marker';
    $event->onOneServer = true;
    $event->shouldReceive('filtersPass')->andReturnTrue();
    $event->shouldReceive('isRepeatable')->andReturnFalse();
    $event->shouldReceive('getSummaryForDisplay')->andReturn('private-scheduler-summary-marker');
    $event->shouldNotReceive('run');

    $schedule = Mockery::mock(Schedule::class);
    $schedule->shouldReceive('dueEvents')->once()->andReturn(collect([$event]));
    $schedule->shouldReceive('serverShouldRun')->once()->andReturnFalse();
    app()->instance(Schedule::class, $schedule);

    expect(Artisan::call('schedule:run'))->toBe(0)
        ->and(Artisan::output())->toContain('Scheduled task already claimed: scheduled task')
        ->not->toContain('private-scheduler-summary-marker');
});

it('continues later due tasks when failure notification and logging themselves fail', function (): void {
    configureSyntheticSchedulerProfile();
    $failed = Mockery::mock(Event::class);
    $failed->command = 'reports:cleanup-exports --execute';
    $failed->shouldReceive('filtersPass')->andReturnTrue();
    $failed->shouldReceive('isRepeatable')->andReturnFalse();
    $failed->shouldReceive('run')->once()->andThrow(new RuntimeException('private-scheduler-task-marker'));

    $next = Mockery::mock(Event::class);
    $next->command = 'reports:redispatch-pending --execute';
    $next->exitCode = 0;
    $next->shouldReceive('filtersPass')->andReturnTrue();
    $next->shouldReceive('isRepeatable')->andReturnFalse();
    $next->shouldReceive('run')->once();

    app('events')->listen(ScheduledTaskFailed::class, fn () => throw new RuntimeException('private-scheduler-listener-marker'));
    Log::partialMock()->shouldReceive('error')->once()->andThrow(new RuntimeException('private-scheduler-log-marker'));

    $schedule = Mockery::mock(Schedule::class);
    $schedule->shouldReceive('dueEvents')->once()->andReturn(collect([$failed, $next]));
    app()->instance(Schedule::class, $schedule);

    expect(Artisan::call('schedule:run'))->toBe(1)
        ->and(Artisan::output())->toContain('SCHEDULER_TASK_FAILED: reports:cleanup-exports')
        ->toContain('SCHEDULER_DIAGNOSTICS')
        ->toContain('Scheduled task completed: reports:redispatch-pending')
        ->not->toContain('private-scheduler-');
});
