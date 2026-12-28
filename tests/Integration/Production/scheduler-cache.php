<?php

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->configurationIsCached() || config('app.env') !== 'production') {
    throw new RuntimeException('Expected a cached production profile.');
}

$schedule = $app->make(Schedule::class);
$contracts = [
    'sanctum:prune-expired --hours=24' => ['0 0 * * *', 120, []],
    'reports:cleanup-exports --execute' => ['*/5 * * * *', 30, ['production']],
    'reports:redispatch-pending --execute' => ['2-59/5 * * * *', 30, ['production']],
];

foreach ($contracts as $command => [$expression, $lease, $environments]) {
    $events = collect($schedule->events())->filter(fn ($event): bool => str_contains((string) $event->command, $command));
    $event = $events->first();

    if ($events->count() !== 1 || $event->expression !== $expression || $event->expiresAt !== $lease
        || $event->environments !== $environments || ! $event->onOneServer || ! $event->withoutOverlapping
        || $event->runInBackground || $event->runsInMaintenanceMode()) {
        throw new RuntimeException('Cached scheduler registration mismatch.');
    }
}

Carbon::setTestNow(Carbon::parse('2026-12-28 00:02:00', 'UTC'));

try {
    $due = $schedule->dueEvents($app);

    if ($due->count() !== 1 || ! str_contains($due->first()->command, 'reports:redispatch-pending --execute')) {
        throw new RuntimeException('Cached scheduler due-time mismatch.');
    }
} finally {
    Carbon::setTestNow();
}

// Exercise the registered native command without ever running a real task
// or resolving a database-backed cache against the synthetic MySQL profile.
$mock = Mockery::mock(Schedule::class);
$mock->shouldReceive('dueEvents')->once()->andReturn(collect());
$app->instance(Schedule::class, $mock);
$app->instance(CacheRepository::class, new Repository(new ArrayStore));

try {
    if (Artisan::call('schedule:run') !== 0 || DB::getConnections() !== []) {
        throw new RuntimeException('Cached scheduler startup verification failed.');
    }
} finally {
    Mockery::close();
}

echo "Cached production scheduler verification passed.\n";
