<?php

use App\Jobs\GenerateReportExport;
use App\Services\ProductionConfigurationValidator;
use App\Services\ProductionQueueWorkerRuntime;
use Dotenv\Dotenv;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Support\ProductionCacheFixture;
use Tests\Support\ProductionDatabaseFixture;
use Tests\Support\ProductionQueueFixture;
use Tests\Support\ProductionSessionFixture;
use Tests\Support\ProductionStorageFixture;

function runProductionQueueCheck(array $options = ['--require-production' => true]): array
{
    $queue = config('queue');
    $database = config('database');
    $connections = DB::getConnections();
    $resolved = [app()->resolved('queue'), app()->resolved('queue.worker'), app()->resolved('queue.failer')];

    $status = Artisan::call('security:check-production', $options);
    $output = Artisan::output();

    expect(config('queue'))->toBe($queue)
        ->and(config('database'))->toBe($database)
        ->and(DB::getConnections())->toBe($connections)
        ->and([app()->resolved('queue'), app()->resolved('queue.worker'), app()->resolved('queue.failer')])->toBe($resolved);

    return [$status, $output];
}

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.cipher' => 'AES-256-CBC',
        'app.previous_keys' => [],
        'app.url' => 'https://student-management.example.test',
        'security.transport.trusted_proxies' => [],
        'security.transport.trusted_hosts' => [],
        'security.headers.hsts.enabled' => false,
        'security.headers.hsts.max_age' => 31536000,
        'security.headers.hsts.include_subdomains' => false,
        ...ProductionSessionFixture::configuration(),
        ...ProductionDatabaseFixture::configuration(),
        ...ProductionCacheFixture::configuration(),
        ...ProductionQueueFixture::configuration(),
        ...ProductionStorageFixture::configuration(),
    ]);
});

afterEach(function (): void {
    config(['database.default' => 'sqlite']);
});

it('rejects unverified, nonpersistent or malformed production queue connections', function (mixed $connection): void {
    config(['queue.default' => $connection]);

    [$status, $output] = runProductionQueueCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('QUEUE_CONNECTION')
        ->not->toContain('private-queue-config-marker')
        ->and(config('queue.default'))->toBe($connection);
})->with([
    'inline sync queue' => ['sync'],
    'deferred queue' => ['deferred'],
    'background queue' => ['background'],
    'failover queue' => ['failover'],
    'unverified Redis queue' => ['redis'],
    'unverified SQS queue' => ['sqs'],
    'unverified Beanstalkd queue' => ['beanstalkd'],
    'null driver' => ['null'],
    'unknown connection' => ['private-queue-config-marker'],
    'empty connection' => [''],
    'missing connection' => [null],
    'array connection' => [['database']],
    'boolean connection' => [false],
    'case-variant alias' => ['DATABASE'],
]);

it('rejects a malformed or mismatched database queue connection without resolving it', function (mixed $connection): void {
    config(['queue.connections.database' => $connection]);

    [$status, $output] = runProductionQueueCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('QUEUE_CONNECTION')
        ->not->toContain('private-queue-config-marker');
})->with([
    'missing database connection' => [null],
    'string configuration' => ['private-queue-config-marker'],
    'boolean configuration' => [true],
    'empty configuration' => [[]],
    'inline driver alias' => [['driver' => 'sync']],
    'failover driver alias' => [['driver' => 'failover']],
    'nonscalar database driver' => [['driver' => ['database']]],
]);

it('rejects queue connection, migration table and default queue overrides', function (string $setting, string $label, mixed $value): void {
    $key = 'queue.connections.database.'.$setting;
    config([$key => $value]);

    [$status, $output] = runProductionQueueCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-queue-config-marker')
        ->and(config($key))->toBe($value);
})->with([
    'alternate database' => ['connection', 'DB_QUEUE_CONNECTION', 'sqlite'],
    'unknown database' => ['connection', 'DB_QUEUE_CONNECTION', 'private-queue-config-marker'],
    'empty database' => ['connection', 'DB_QUEUE_CONNECTION', ''],
    'array database' => ['connection', 'DB_QUEUE_CONNECTION', ['mysql']],
    'boolean database' => ['connection', 'DB_QUEUE_CONNECTION', false],
    'unverified queue table' => ['table', 'DB_QUEUE_TABLE', 'other_jobs'],
    'failed table as queue' => ['table', 'DB_QUEUE_TABLE', 'failed_jobs'],
    'malformed table identifier' => ['table', 'DB_QUEUE_TABLE', 'jobs;private-queue-config-marker'],
    'empty queue table' => ['table', 'DB_QUEUE_TABLE', ''],
    'missing queue table' => ['table', 'DB_QUEUE_TABLE', null],
    'array queue table' => ['table', 'DB_QUEUE_TABLE', ['jobs']],
    'report queue as application default' => ['queue', 'DB_QUEUE', 'report-exports'],
    'unverified queue name' => ['queue', 'DB_QUEUE', 'private-queue-config-marker'],
    'multiple queues' => ['queue', 'DB_QUEUE', 'default,report-exports'],
    'empty queue name' => ['queue', 'DB_QUEUE', ''],
    'missing queue name' => ['queue', 'DB_QUEUE', null],
    'array queue name' => ['queue', 'DB_QUEUE', ['default']],
]);

it('rejects reservation leases that are malformed or unsafe for the documented export timeout and recovery window', function (mixed $seconds): void {
    config(['queue.connections.database.retry_after' => $seconds]);

    [$status, $output] = runProductionQueueCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('DB_QUEUE_RETRY_AFTER')
        ->not->toContain('private-queue-config-marker')
        ->and(config('queue.connections.database.retry_after'))->toBe($seconds);
})->with([
    'zero lease' => [0],
    'negative lease' => [-1],
    'lease equals report job timeout' => [60],
    'insufficient timeout margin' => [61],
    'one second below verified minimum' => [89],
    'excessive lease before stale recovery' => [901],
    'lease exceeds stale processing threshold' => [1800],
    'partially numeric lease' => ['90private-queue-config-marker'],
    'scientific notation' => ['9e1'],
    'decimal string' => ['90.0'],
    'float lease' => [90.0],
    'leading zero' => ['090'],
    'leading plus' => ['+90'],
    'leading space' => [' 90'],
    'trailing space' => ['90 '],
    'boolean lease' => [true],
    'missing lease' => [null],
    'empty lease' => [''],
    'array lease' => [[90]],
    'numeric overflow' => ['9999999999999999999999999999'],
]);

it('requires explicit dispatch after database commit in production', function (mixed $afterCommit): void {
    config(['queue.connections.database.after_commit' => $afterCommit]);

    [$status, $output] = runProductionQueueCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('DB_QUEUE_AFTER_COMMIT')
        ->not->toContain('private-queue-config-marker')
        ->and(config('queue.connections.database.after_commit'))->toBe($afterCommit);
})->with([
    'inline transaction dispatch' => [false],
    'ambiguous string switch' => ['true'],
    'numeric switch' => [1],
    'string numeric switch' => ['1'],
    'malformed switch' => ['private-queue-config-marker'],
    'missing switch' => [null],
    'array switch' => [[true]],
]);

it('rejects failed-job and batch storage settings that bypass the validated MySQL database or migrations', function (string $key, string $label, mixed $value): void {
    config([$key => $value]);

    [$status, $output] = runProductionQueueCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-queue-config-marker')
        ->and(config($key))->toBe($value);
})->with([
    'discard failed jobs' => ['queue.failed.driver', 'QUEUE_FAILED_DRIVER', 'null'],
    'file failed jobs' => ['queue.failed.driver', 'QUEUE_FAILED_DRIVER', 'file'],
    'unverified legacy database failed driver' => ['queue.failed.driver', 'QUEUE_FAILED_DRIVER', 'database'],
    'unverified DynamoDB failed driver' => ['queue.failed.driver', 'QUEUE_FAILED_DRIVER', 'dynamodb'],
    'unknown failed driver' => ['queue.failed.driver', 'QUEUE_FAILED_DRIVER', 'private-queue-config-marker'],
    'missing failed driver' => ['queue.failed.driver', 'QUEUE_FAILED_DRIVER', null],
    'array failed driver' => ['queue.failed.driver', 'QUEUE_FAILED_DRIVER', ['database-uuids']],
    'alternate failed database' => ['queue.failed.database', 'QUEUE_FAILED_DATABASE', 'sqlite'],
    'unknown failed database' => ['queue.failed.database', 'QUEUE_FAILED_DATABASE', 'private-queue-config-marker'],
    'implicit failed database' => ['queue.failed.database', 'QUEUE_FAILED_DATABASE', null],
    'array failed database' => ['queue.failed.database', 'QUEUE_FAILED_DATABASE', ['mysql']],
    'unverified failed table' => ['queue.failed.table', 'QUEUE_FAILED_TABLE', 'jobs'],
    'malformed failed table' => ['queue.failed.table', 'QUEUE_FAILED_TABLE', 'failed_jobs;private-queue-config-marker'],
    'missing failed table' => ['queue.failed.table', 'QUEUE_FAILED_TABLE', null],
    'array failed table' => ['queue.failed.table', 'QUEUE_FAILED_TABLE', ['failed_jobs']],
    'alternate batch database' => ['queue.batching.database', 'QUEUE_BATCH_DATABASE', 'sqlite'],
    'unknown batch database' => ['queue.batching.database', 'QUEUE_BATCH_DATABASE', 'private-queue-config-marker'],
    'implicit batch database' => ['queue.batching.database', 'QUEUE_BATCH_DATABASE', null],
    'array batch database' => ['queue.batching.database', 'QUEUE_BATCH_DATABASE', ['mysql']],
    'unverified batch table' => ['queue.batching.table', 'QUEUE_BATCH_TABLE', 'jobs'],
    'malformed batch table' => ['queue.batching.table', 'QUEUE_BATCH_TABLE', 'job_batches;private-queue-config-marker'],
    'missing batch table' => ['queue.batching.table', 'QUEUE_BATCH_TABLE', null],
    'array batch table' => ['queue.batching.table', 'QUEUE_BATCH_TABLE', ['job_batches']],
]);

it('reports multiple queue violations without exposing configured values or resolving a queue service', function (): void {
    config([
        'queue.default' => 'private-queue-driver-marker',
        'queue.connections.database.connection' => 'private-queue-connection-marker',
        'queue.connections.database.table' => 'private-queue-table-marker',
        'queue.connections.database.queue' => 'private-queue-name-marker',
        'queue.connections.database.retry_after' => 'private-queue-lease-marker',
        'queue.connections.database.after_commit' => 'private-queue-commit-marker',
        'queue.failed.driver' => 'private-queue-failed-driver-marker',
        'queue.failed.database' => 'private-queue-failed-database-marker',
        'queue.failed.table' => 'private-queue-failed-table-marker',
        'queue.batching.database' => 'private-queue-batch-database-marker',
        'queue.batching.table' => 'private-queue-batch-table-marker',
    ]);

    [$status, $output] = runProductionQueueCheck();

    $labels = ['QUEUE_CONNECTION', 'DB_QUEUE_CONNECTION', 'DB_QUEUE_TABLE', 'DB_QUEUE', 'DB_QUEUE_RETRY_AFTER', 'DB_QUEUE_AFTER_COMMIT', 'QUEUE_FAILED_DRIVER', 'QUEUE_FAILED_DATABASE', 'QUEUE_FAILED_TABLE', 'QUEUE_BATCH_DATABASE', 'QUEUE_BATCH_TABLE'];

    expect($status)->toBe(1)
        ->and($output)->toContain(...$labels)
        ->not->toContain('private-queue-')
        ->not->toContain('synthetic-db-password-only!');

    $violations = app(ProductionConfigurationValidator::class)->violations();

    expect(array_keys($violations))->toContain(...$labels)
        ->and(implode(' ', $violations))->not->toContain('private-queue-');
});

it('accepts the supported persistent database queue profiles without connecting to MySQL', function (array $overrides): void {
    config($overrides);

    [$status, $output] = runProductionQueueCheck();

    expect($status)->toBe(0)
        ->and($output)->toContain('passed')
        ->not->toContain('synthetic-db-password-only!');
})->with([
    'documented production profile' => [[]],
    'explicit validated MySQL connection' => [['queue.connections.database.connection' => 'mysql']],
    'canonical minimum string lease' => [['queue.connections.database.retry_after' => '90']],
    'larger bounded lease' => [['queue.connections.database.retry_after' => 120]],
    'maximum bounded lease' => [['queue.connections.database.retry_after' => 900]],
    'canonical maximum string lease' => [['queue.connections.database.retry_after' => '900']],
]);

it('preserves local and testing queue behavior without requiring production worker prerequisites', function (string $environment): void {
    config([
        'app.env' => $environment,
        'database.default' => 'sqlite',
        'queue.default' => 'sync',
        'queue.connections.database.after_commit' => false,
        'queue.connections.database.retry_after' => 30,
    ]);

    [$status, $output] = runProductionQueueCheck([]);

    expect($status)->toBe(0)
        ->and($output)->toContain('skipped')
        ->and(config('queue.default'))->toBe('sync');
})->with(['local', 'testing']);

it('preserves invalid reservation lease environment values instead of coercing them to safe-looking integers', function (string $value): void {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo json_encode(require "config/queue.php", JSON_THROW_ON_ERROR);'],
        base_path(),
        ['APP_ENV' => 'production', 'DB_QUEUE_RETRY_AFTER' => $value],
    );
    $process->mustRun();
    $resolved = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($resolved['connections']['database']['retry_after'])->toBe($value);

    config(['queue.connections.database.retry_after' => $resolved['connections']['database']['retry_after']]);

    [$status, $output] = runProductionQueueCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('DB_QUEUE_RETRY_AFTER')
        ->not->toContain('private-queue-config-marker');
})->with([
    'partially numeric' => ['90private-queue-config-marker'],
    'scientific notation' => ['9e1'],
    'decimal notation' => ['90.0'],
    'leading zero' => ['090'],
    'leading plus' => ['+90'],
    'empty lease' => [''],
    'overflow' => ['9999999999999999999999999999'],
]);

it('preserves explicit after-commit environment values for validation', function (string $value, mixed $expected): void {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo json_encode(require "config/queue.php", JSON_THROW_ON_ERROR);'],
        base_path(),
        ['APP_ENV' => 'production', 'DB_QUEUE_AFTER_COMMIT' => $value],
    );
    $process->mustRun();
    $resolved = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($resolved['connections']['database']['after_commit'])->toBe($expected);

    config(['queue.connections.database.after_commit' => $expected]);

    [$status, $output] = runProductionQueueCheck();

    expect($status)->toBe($expected === true ? 0 : 1)
        ->and($output)->not->toContain('private-queue-config-marker');
})->with([
    'explicit enabled' => ['true', true],
    'explicit disabled' => ['false', false],
    'numeric switch' => ['1', '1'],
    'malformed switch' => ['private-queue-config-marker', 'private-queue-config-marker'],
    'empty switch' => ['', ''],
]);

it('sets the production after-commit default while retaining local and testing defaults', function (string $environment, bool $afterCommit): void {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo json_encode(require "config/queue.php", JSON_THROW_ON_ERROR);'],
        base_path(),
        ['APP_ENV' => $environment, 'DB_QUEUE_AFTER_COMMIT' => false, 'DB_QUEUE_RETRY_AFTER' => false],
    );
    $process->mustRun();
    $resolved = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($resolved['connections']['database']['after_commit'])->toBe($afterCommit)
        ->and($resolved['connections']['database']['retry_after'])->toBe(90);
})->with([
    'production' => ['production', true],
    'local' => ['local', false],
    'testing' => ['testing', false],
]);

it('documents the verified production queue profile in the environment template', function (): void {
    $template = Dotenv::parse(file_get_contents(base_path('.env.production.example')));

    expect($template['QUEUE_CONNECTION'])->toBe('database')
        ->and($template)->toHaveKey('DB_QUEUE_RETRY_AFTER', '90')
        ->and($template)->toHaveKey('DB_QUEUE_AFTER_COMMIT', 'true')
        ->and($template)->toHaveKey('QUEUE_FAILED_DRIVER', 'database-uuids');
});

it('preserves the existing dedicated report job retry and timeout contract', function (): void {
    $job = new GenerateReportExport(123);

    expect($job->queue)->toBe('report-exports')
        ->and($job->timeout)->toBe(60)
        ->and($job->tries)->toBe(1)
        ->and($job->failOnTimeout)->toBeTrue();

    $job->afterCommit();

    expect($job->afterCommit)->toBeTrue();
});

/**
 * Verify a fresh configuration-only CLI process using synthetic credentials,
 * never a real queue worker or a production MySQL endpoint.
 */
function freshProductionQueuePreflight(array $overrides): array
{
    $cachePath = tempnam(sys_get_temp_dir(), 'sms-queue-preflight-');
    expect($cachePath)->toBeString();
    unlink($cachePath);

    try {
        $process = new Process(
            [PHP_BINARY, 'artisan', 'security:check-production', '--require-production', '--no-interaction'],
            base_path(),
            array_replace([
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
                'APP_PREVIOUS_KEYS' => '',
                'APP_URL' => 'https://student-management.example.test',
                'APP_CONFIG_CACHE' => $cachePath,
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => '127.0.0.1',
                'DB_PORT' => '3306',
                'DB_DATABASE' => 'student_management_ci',
                'DB_USERNAME' => 'sms_ci',
                'DB_PASSWORD' => 'synthetic-private-queue-db-password',
                'DB_URL' => '',
                'DB_SOCKET' => '',
                'CACHE_STORE' => 'database',
                'CACHE_LIMITER' => 'database',
                'CACHE_PREFIX' => 'sms-prod-campus-a:',
                'DB_CACHE_CONNECTION' => 'null',
                'DB_CACHE_TABLE' => 'cache',
                'DB_CACHE_LOCK_CONNECTION' => 'null',
                'DB_CACHE_LOCK_TABLE' => 'null',
                'SESSION_DRIVER' => 'database',
                'SESSION_CONNECTION' => 'null',
                'SESSION_LIFETIME' => '120',
                'SESSION_ENCRYPT' => 'true',
                'SESSION_SECURE_COOKIE' => 'true',
                'SESSION_HTTP_ONLY' => 'true',
                'SESSION_SAME_SITE' => 'lax',
                'SESSION_DOMAIN' => 'null',
                'SESSION_PATH' => '/',
                'SESSION_EXPIRE_ON_CLOSE' => 'false',
                'SESSION_PARTITIONED_COOKIE' => 'false',
                'SESSION_COOKIE' => 'sms-queue-preflight-session',
                'QUEUE_CONNECTION' => 'database',
                'DB_QUEUE_CONNECTION' => 'null',
                'DB_QUEUE_TABLE' => 'jobs',
                'DB_QUEUE' => 'default',
                'DB_QUEUE_RETRY_AFTER' => '90',
                'DB_QUEUE_AFTER_COMMIT' => 'true',
                'QUEUE_FAILED_DRIVER' => 'database-uuids',
                'MAIL_MAILER' => 'array',
                'LOG_CHANNEL' => 'stderr',
                'SECURITY_TRUSTED_PROXIES' => '',
                'SECURITY_TRUSTED_HOSTS' => '',
                'SECURITY_HSTS_ENABLED' => 'false',
                'SECURITY_HSTS_MAX_AGE' => '31536000',
                'SECURITY_HSTS_INCLUDE_SUBDOMAINS' => 'false',
            ], $overrides),
        );
        $process->run();

        return [$process->getExitCode(), $process->getOutput(), $process->getErrorOutput()];
    } finally {
        if (is_file($cachePath)) {
            unlink($cachePath);
        }
    }
}

it('returns only confidential queue preflight diagnostics during fresh CLI bootstrap', function (array $overrides, string $label): void {
    [$status, $output, $errors] = freshProductionQueuePreflight($overrides);

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-queue-bootstrap-marker')
        ->not->toContain('synthetic-private-queue-db-password')
        ->not->toContain('SQLSTATE')
        ->and($errors)->not->toContain('private-queue-bootstrap-marker')
        ->not->toContain('synthetic-private-queue-db-password')
        ->not->toContain('SQLSTATE');
})->with([
    'unknown queue connection' => [['QUEUE_CONNECTION' => 'private-queue-bootstrap-marker'], 'QUEUE_CONNECTION'],
    'unknown database queue connection' => [['DB_QUEUE_CONNECTION' => 'private-queue-bootstrap-marker'], 'DB_QUEUE_CONNECTION'],
    'unsafe reservation lease' => [['DB_QUEUE_RETRY_AFTER' => '90private-queue-bootstrap-marker'], 'DB_QUEUE_RETRY_AFTER'],
    'unsafe transaction dispatch' => [['DB_QUEUE_AFTER_COMMIT' => 'private-queue-bootstrap-marker'], 'DB_QUEUE_AFTER_COMMIT'],
    'unknown failed-job provider' => [['QUEUE_FAILED_DRIVER' => 'private-queue-bootstrap-marker'], 'QUEUE_FAILED_DRIVER'],
]);

it('passes the fresh synthetic production queue preflight without opening a database connection', function (): void {
    [$status, $output, $errors] = freshProductionQueuePreflight([]);

    expect($status)->toBe(0)
        ->and($output)->toContain('passed')
        ->not->toContain('synthetic-private-queue-db-password')
        ->and($errors)->not->toContain('synthetic-private-queue-db-password');
});

/**
 * Capture native worker startup without allowing any real worker loop or
 * job processing. Backend configuration is synthetic; the mock never connects.
 */
function captureQueueWorkerStartup(): array
{
    app()->instance('cache.store', new Repository(new ArrayStore));
    test()->mock(ProductionQueueWorkerRuntime::class, fn ($mock) => $mock->shouldReceive('supportsTimeouts')->andReturnTrue());
    $calls = new ArrayObject;
    $worker = Mockery::mock(Worker::class);
    $worker->shouldReceive('setName', 'setCache')->andReturnSelf();
    $worker->shouldReceive('runNextJob')->andReturnUsing(function ($connection, $queue, WorkerOptions $options) use ($calls): void {
        $calls[] = [$connection, $queue, (int) $options->timeout, (int) $options->maxTries];
    });
    $worker->shouldReceive('daemon')->andReturnUsing(function ($connection, $queue, WorkerOptions $options) use ($calls): int {
        $calls[] = [$connection, $queue, (int) $options->timeout, (int) $options->maxTries];

        return 0;
    });

    app()->instance('queue.worker', $worker);
    app()->instance(Worker::class, $worker);

    return [$calls, [
        'connection' => 'database',
        '--queue' => 'report-exports',
        '--tries' => '1',
        '--timeout' => '60',
        '--max-jobs' => '1',
        '--stop-when-empty' => true,
        '--sleep' => '0',
    ]];
}

it('rejects unsafe production worker arguments before processing jobs or exposing their values', function (array $overrides, string $label): void {
    [$calls, $arguments] = captureQueueWorkerStartup();

    $status = Artisan::call('queue:work', array_replace($arguments, $overrides));
    $output = Artisan::output();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-queue-worker-marker')
        ->and($calls->count())->toBe(0);
})->with([
    'inline connection' => [['connection' => 'sync'], 'QUEUE_WORKER_CONNECTION'],
    'unverified connection' => [['connection' => 'private-queue-worker-marker'], 'QUEUE_WORKER_CONNECTION'],
    'multiple queue names' => [['--queue' => 'default,report-exports'], 'QUEUE_WORKER_QUEUE'],
    'unverified queue name' => [['--queue' => 'private-queue-worker-marker'], 'QUEUE_WORKER_QUEUE'],
    'whitespace queue name' => [['--queue' => ' report-exports'], 'QUEUE_WORKER_QUEUE'],
    'disabled timeout' => [['--timeout' => '0'], 'QUEUE_WORKER_TIMEOUT'],
    'negative timeout' => [['--timeout' => '-1'], 'QUEUE_WORKER_TIMEOUT'],
    'shorter undocumented report timeout' => [['--timeout' => '30'], 'QUEUE_WORKER_TIMEOUT'],
    'timeout equals reservation lease' => [['--timeout' => '90'], 'QUEUE_WORKER_TIMEOUT'],
    'partially numeric timeout' => [['--timeout' => '60private-queue-worker-marker'], 'QUEUE_WORKER_TIMEOUT'],
    'leading zero timeout' => [['--timeout' => '060'], 'QUEUE_WORKER_TIMEOUT'],
    'unlimited attempts' => [['--tries' => '0'], 'QUEUE_WORKER_TRIES'],
    'multiple attempts' => [['--tries' => '2'], 'QUEUE_WORKER_TRIES'],
    'negative attempts' => [['--tries' => '-1'], 'QUEUE_WORKER_TRIES'],
    'partially numeric attempts' => [['--tries' => '1private-queue-worker-marker'], 'QUEUE_WORKER_TRIES'],
]);

it('rejects a worker startup when the reservation lease is below the verified timeout margin', function (): void {
    [$calls, $arguments] = captureQueueWorkerStartup();
    config(['queue.connections.database.retry_after' => 60]);

    $status = Artisan::call('queue:work', $arguments);

    expect($status)->toBe(1)
        ->and(Artisan::output())->toContain('DB_QUEUE_RETRY_AFTER')
        ->and($calls->count())->toBe(0);
});

it('passes the approved worker configuration to the native worker without starting a real worker', function (string $queue): void {
    [$calls, $arguments] = captureQueueWorkerStartup();

    $status = Artisan::call('queue:work', array_replace($arguments, ['--queue' => $queue]));

    expect($status)->toBe(0)
        ->and($calls->getArrayCopy())->toBe([['database', $queue, 60, 1]]);
})->with(['report-exports', 'default']);

it('preserves non-production short-timeout worker scenarios', function (): void {
    [$calls, $arguments] = captureQueueWorkerStartup();
    config(['app.env' => 'testing']);

    $status = Artisan::call('queue:work', array_replace($arguments, [
        '--queue' => 'testing-probe',
        '--once' => true,
        '--timeout' => '10',
        '--tries' => '2',
    ]));

    expect($status)->toBe(0)
        ->and($calls->getArrayCopy())->toBe([['database', 'testing-probe', 10, 2]]);
});

it('keeps the actual isolated database queue reservation until retry_after elapses', function (): void {
    config([
        'database.default' => 'sqlite',
        'queue.connections.database.connection' => 'sqlite',
        'queue.connections.database.retry_after' => 90,
    ]);
    $this->freezeSecond();

    $queue = Queue::connection('database');
    $id = $queue->pushRaw('{"probe":true}', 'report-exports');
    $first = $queue->pop('report-exports');

    expect($first)->not->toBeNull()
        ->and((string) $first->getJobId())->toBe((string) $id)
        ->and($first->attempts())->toBe(1);

    $this->travel(89)->seconds();
    expect($queue->pop('report-exports'))->toBeNull();

    $this->travel(1)->second();
    $second = $queue->pop('report-exports');

    expect($second)->not->toBeNull()
        ->and((string) $second->getJobId())->toBe((string) $id)
        ->and($second->attempts())->toBe(2);

    $second->delete();
    expect(DB::table('jobs')->count())->toBe(0);
});

it('rejects the native one-shot worker mode in production because it cannot enforce daemon timeouts', function (): void {
    [$calls, $arguments] = captureQueueWorkerStartup();

    expect(Artisan::call('queue:work', [...$arguments, '--once' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('QUEUE_WORKER_MODE')
        ->and($calls->count())->toBe(0);
});

it('rejects production workers without timeout signal support', function (): void {
    [$calls, $arguments] = captureQueueWorkerStartup();
    test()->mock(ProductionQueueWorkerRuntime::class, fn ($mock) => $mock->shouldReceive('supportsTimeouts')->andReturnFalse());

    expect(Artisan::call('queue:work', $arguments))->toBe(1)
        ->and(Artisan::output())->toContain('QUEUE_WORKER_SIGNALS')
        ->and($calls->count())->toBe(0);
});

it('rejects production JSON worker output before any job can expose exception details', function (): void {
    [$calls, $arguments] = captureQueueWorkerStartup();

    expect(Artisan::call('queue:work', [...$arguments, '--json' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('QUEUE_WORKER_OUTPUT')
        ->and($calls->count())->toBe(0);
});

it('rejects invalid worker prerequisites before resolving worker and cache services', function (array $overrides, string $label): void {
    config($overrides);
    test()->mock(ProductionQueueWorkerRuntime::class, fn ($mock) => $mock->shouldReceive('supportsTimeouts')->andReturnTrue());
    $resolutions = 0;

    foreach (['queue.worker', 'cache.store'] as $binding) {
        app()->bind($binding, function () use (&$resolutions): never {
            $resolutions++;

            throw new RuntimeException('private-queue-resolution-marker');
        });
    }

    expect(Artisan::call('queue:work', ['--timeout' => '60', '--tries' => '1']))->toBe(1)
        ->and(Artisan::output())->toContain($label)
        ->not->toContain('private-queue-resolution-marker')
        ->and($resolutions)->toBe(0);
})->with([
    'invalid queue driver' => [['queue.default' => 'private-queue-config-marker'], 'QUEUE_CONNECTION'],
    'invalid shared cache' => [['cache.default' => 'private-queue-config-marker'], 'CACHE_STORE'],
    'invalid database' => [['database.connections.mysql.host' => 'private-queue-config-marker;port=1'], 'DB_HOST'],
    'invalid retry lease' => [['queue.connections.database.retry_after' => 60], 'DB_QUEUE_RETRY_AFTER'],
]);

it('returns confidential diagnostics for an exception resolving native worker dependencies', function (string $binding): void {
    [, $arguments] = captureQueueWorkerStartup();
    app()->bind($binding, fn () => throw new RuntimeException('private-queue-startup-marker'));

    expect(Artisan::call('queue:work', $arguments))->toBe(1)
        ->and(Artisan::output())->toContain('QUEUE_WORKER_STARTUP')
        ->not->toContain('private-queue-startup-marker')
        ->not->toContain('RuntimeException');
})->with(['queue.worker', 'cache.store']);

it('returns confidential diagnostics when an exception escapes the native production worker', function (): void {
    [, $arguments] = captureQueueWorkerStartup();
    $worker = Mockery::mock(Worker::class);
    $worker->shouldReceive('setName', 'setCache')->andReturnSelf();
    $worker->shouldReceive('daemon')->once()->andThrow(new RuntimeException('private-queue-daemon-marker'));
    app()->instance('queue.worker', $worker);

    expect(Artisan::call('queue:work', $arguments))->toBe(1)
        ->and(Artisan::output())->toContain('QUEUE_WORKER_STARTUP')
        ->not->toContain('private-queue-daemon-marker')
        ->not->toContain('RuntimeException');
});

it('uses the approved default connection and queue when worker options are omitted', function (): void {
    [$calls, $arguments] = captureQueueWorkerStartup();
    unset($arguments['connection'], $arguments['--queue'], $arguments['--timeout'], $arguments['--tries']);

    expect(Artisan::call('queue:work', $arguments))->toBe(0)
        ->and($calls->getArrayCopy())->toBe([['database', 'default', 60, 1]]);
});

it('uses the resolved database after-commit default for actual queue dispatch', function (string $mode): void {
    config([
        'database.default' => 'sqlite',
        'queue.connections.database.connection' => 'sqlite',
    ]);

    $queue = Queue::connection('database');
    $job = new GenerateReportExport(123);
    expect($job->afterCommit)->toBeNull();

    DB::beginTransaction();

    try {
        match ($mode) {
            'push' => $queue->push($job, '', 'report-exports'),
            'later' => $queue->later(60, $job, '', 'report-exports'),
            'bulk' => $queue->bulk([$job, new GenerateReportExport(456)], '', 'report-exports'),
        };

        expect(DB::table('jobs')->count())->toBe(0);

        DB::commit();
    } catch (Throwable $exception) {
        DB::rollBack();

        throw $exception;
    }

    expect(DB::table('jobs')->where('queue', 'report-exports')->count())->toBe($mode === 'bulk' ? 2 : 1);
})->with(['push', 'later', 'bulk']);

it('discards queued dispatches when an enclosing transaction rolls back', function (bool $commitInner): void {
    config([
        'database.default' => 'sqlite',
        'queue.connections.database.connection' => 'sqlite',
    ]);

    $queue = Queue::connection('database');
    DB::beginTransaction();
    DB::beginTransaction();

    try {
        $queue->push(new GenerateReportExport(123), '', 'report-exports');
        expect(DB::table('jobs')->count())->toBe(0);

        if ($commitInner) {
            DB::commit();
        } else {
            DB::rollBack();
        }

        expect(DB::table('jobs')->count())->toBe(0);
    } finally {
        DB::rollBack();
    }

    expect(DB::table('jobs')->count())->toBe(0);

    DB::transaction(fn () => $queue->push(new GenerateReportExport(456), '', 'report-exports'));

    expect(DB::table('jobs')->count())->toBe(1);
})->with(['inner commit then outer rollback' => [true], 'inner rollback then outer rollback' => [false]]);
