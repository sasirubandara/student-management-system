<?php

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->configurationIsCached() || config('app.env') !== 'production') {
    throw new RuntimeException('Expected a cached production configuration.');
}

$calls = [];
$worker = Mockery::mock(Worker::class);
$worker->shouldReceive('setName', 'setCache')->andReturnSelf();
$worker->shouldReceive('daemon')->once()->andReturnUsing(function ($connection, $queue, WorkerOptions $options) use (&$calls): int {
    $calls[] = [$connection, $queue, (int) $options->timeout, (int) $options->maxTries];

    return 0;
});
$app->instance('queue.worker', $worker);
$app->instance('cache.store', new Repository(new ArrayStore));

try {
    $status = Artisan::call('queue:work', [
        '--queue' => 'report-exports',
        '--max-jobs' => '1',
        '--stop-when-empty' => true,
        '--timeout' => '60',
        '--tries' => '1',
    ]);

    if ($status !== 0 || $calls !== [['database', 'report-exports', 60, 1]] || DB::getConnections() !== []) {
        throw new RuntimeException('Cached queue worker verification failed.');
    }
} finally {
    Mockery::close();
}

echo "Cached production worker startup verification passed.\n";
