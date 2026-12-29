<?php

use App\Http\Middleware\MeasureOperationalRequest;
use App\Logging\ProductionDiagnostic;
use App\Models\User;
use App\Services\Operations\OperationalMonitor;
use App\Services\Operations\OperationalSignals;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    config([
        'operations.enabled' => true,
        'operations.minimum_disk_mb' => 1,
        'operations.expect_backup' => false,
        'cache.default' => 'array',
        'queue.default' => 'sync',
    ]);
});

it('leaves monitoring disabled by default and does not publish a snapshot when disabled', function (): void {
    config(['operations.enabled' => false]);

    $this->artisan('operations:check', ['--json' => true])
        ->expectsOutput('{"status":"disabled"}')
        ->assertFailed();

    expect(app(OperationalSignals::class)->snapshot())->toBeNull()
        ->and(app(OperationalSignals::class)->record('scheduler'))->toBeFalse();
});

it('publishes a healthy fixed snapshot for supported dependencies and exits successfully', function (): void {
    $signals = app(OperationalSignals::class);
    expect($signals->record('scheduler'))->toBeTrue();

    $this->artisan('operations:check')->assertSuccessful();

    $snapshot = $signals->snapshot();
    expect($snapshot)->not->toBeNull()
        ->and(array_keys($snapshot['checks']))->toBe(OperationalSignals::CHECKS)
        ->and($signals->healthy($snapshot['checks']))->toBeTrue()
        ->and($snapshot['checks']['queue_default'])->toBe('not_applicable')
        ->and($snapshot['checks']['backup'])->toBe('not_applicable');
});

it('returns a nonzero status and a bounded alert for a missing scheduler heartbeat', function (): void {
    Log::spy();

    $this->artisan('operations:check')->assertFailed();
    $this->artisan('operations:check')->assertFailed();

    expect(app(OperationalSignals::class)->snapshot()['checks']['scheduler'])->toBe('degraded');

    Log::shouldHaveReceived('warning')->with('Operational health check requires attention.', [
        'check' => 'scheduler',
        'state' => 'degraded',
    ])->once();
});

it('allows an administrator to read only a published snapshot and forbids staff', function (): void {
    $signals = app(OperationalSignals::class);
    $checks = array_fill_keys(OperationalSignals::CHECKS, 'healthy');
    expect($signals->publish($checks))->toBeTrue();

    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $staff = User::factory()->create(['role' => User::ROLE_STAFF]);

    $response = $this->actingAs($admin)->getJson(route('operations.health'))
        ->assertOk()
        ->assertJsonPath('status', 'healthy')
        ->assertJsonPath('checks.database', 'healthy');

    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $this->actingAs($staff)->getJson(route('operations.health'))->assertForbidden();

    $this->actingAsGuest()->getJson(route('operations.health'))->assertUnauthorized();
});

it('rejects stale future malformed and extra-field snapshots', function (): void {
    $signals = app(OperationalSignals::class);
    $checks = array_fill_keys(OperationalSignals::CHECKS, 'healthy');

    foreach ([
        ['checked_at' => now()->timestamp - 181, 'checks' => $checks],
        ['checked_at' => now()->timestamp + 1, 'checks' => $checks],
        ['checked_at' => now()->timestamp, 'checks' => [...$checks, 'secret' => 'private-data']],
        ['checked_at' => now()->timestamp, 'checks' => [...$checks, 'database' => 'private-data']],
    ] as $snapshot) {
        Cache::put('operations:v1:snapshot', $snapshot, 3600);

        expect($signals->snapshot())->toBeNull();
    }

    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $this->actingAs($admin)->getJson(route('operations.health'))
        ->assertStatus(503)
        ->assertExactJson(['status' => 'unavailable']);
});

it('reports degraded snapshots without adding private diagnostic details', function (): void {
    $checks = array_fill_keys(OperationalSignals::CHECKS, 'healthy');
    $checks['database'] = 'unavailable';
    app(OperationalSignals::class)->publish($checks);

    $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
        ->getJson(route('operations.health'))
        ->assertStatus(503)
        ->assertJsonPath('checks.database', 'unavailable')
        ->assertJsonPath('status', 'degraded');
});

it('records only approved queue worker heartbeats and detects their expiry', function (): void {
    Event::dispatch(new Looping('database', 'default'));
    Event::dispatch(new Looping('database', 'report-exports'));
    Event::dispatch(new Looping('database', 'private-payload'));

    $signals = app(OperationalSignals::class);

    expect($signals->freshness('worker_default', 180))->toBe('healthy')
        ->and($signals->freshness('worker_report_exports', 180))->toBe('healthy')
        ->and($signals->record('private-payload'))->toBeFalse();

    $this->travel(181)->seconds();

    expect($signals->freshness('worker_default', 180))->toBe('degraded');
});

it('requires explicit external backup verification before recording a heartbeat', function (): void {
    config(['operations.expect_backup' => true]);
    $signals = app(OperationalSignals::class);

    expect($signals->freshness('backup', 86400))->toBe('degraded');

    $this->artisan('operations:record-verified-backup')->assertFailed();
    $this->artisan('operations:record-verified-backup', ['--verified' => true])->assertSuccessful();

    expect($signals->freshness('backup', 86400))->toBe('healthy');
});

it('checks queue backlog age stale reservations and failed jobs without exposing payloads', function (): void {
    config([
        'queue.default' => 'database',
        'queue.connections.database.connection' => null,
        'queue.connections.database.retry_after' => 90,
        'queue.failed.database' => config('database.default'),
        'queue.failed.driver' => 'database-uuids',
        'operations.queue_backlog_threshold' => 2,
    ]);

    $insert = function (string $queue, int $available, ?int $reserved = null): void {
        DB::table('jobs')->insert([
            'queue' => $queue,
            'payload' => 'private-payload',
            'attempts' => 0,
            'reserved_at' => $reserved,
            'available_at' => $available,
            'created_at' => now()->timestamp,
        ]);
    };

    $monitor = app(OperationalMonitor::class);
    $now = now()->timestamp;

    $insert('default', $now + 3600);
    expect($monitor->checks()['queue_default'])->toBe('healthy');

    $insert('default', $now - 301);
    $insert('report-exports', $now - 100, $now - 91);
    DB::table('failed_jobs')->insert([
        'uuid' => 'test-failed-job',
        'connection' => 'database',
        'queue' => 'default',
        'payload' => 'private-payload',
        'exception' => 'private-exception',
        'failed_at' => now(),
    ]);

    $checks = $monitor->checks();

    expect($checks['queue_default'])->toBe('degraded')
        ->and($checks['queue_report_exports'])->toBe('degraded')
        ->and($checks['failed_jobs'])->toBe('degraded')
        ->and(json_encode($checks))->not->toContain('private-payload', 'private-exception');
});

it('isolates probe exceptions without printing database or cache secrets', function (): void {
    $database = config('database.default');
    $cache = config('cache.default');

    config(['database.default' => 'private-dsn', 'cache.default' => 'private-cache']);

    try {
        $checks = app(OperationalMonitor::class)->checks();
    } finally {
        config(['database.default' => $database, 'cache.default' => $cache]);
    }

    expect($checks['database'])->toBe('unavailable')
        ->and($checks['cache'])->toBe('unavailable')
        ->and($checks['scheduler'])->toBe('unavailable')
        ->and(json_encode($checks))->not->toContain('private-dsn', 'private-cache');
});

it('logs only bounded query duration and never SQL or query bindings', function (): void {
    Log::spy();

    Event::dispatch(new QueryExecuted('select private_payload', ['private-binding'], 700, DB::connection()));
    Event::dispatch(new QueryExecuted('select other_private_payload', [], 800, DB::connection()));

    Log::shouldHaveReceived('warning')->with('Operational slow execution detected.', [
        'signal' => 'query',
        'duration_ms' => 700,
    ])->once();
});

it('isolates monitoring logger failures and preserves the original response', function (): void {
    config(['operations.slow_request_ms' => 10]);
    Log::shouldReceive('warning')->andThrow(new RuntimeException('private-log'));

    $response = app(MeasureOperationalRequest::class)->handle(Request::create('/private-url'), function () {
        usleep(15000);

        return response('original', 201);
    });

    expect($response->getStatusCode())->toBe(201)
        ->and($response->getContent())->toBe('original');
});

it('allows only fixed operational log categories and bounded numeric durations in production', function (): void {
    expect(ProductionDiagnostic::sanitize('Operational slow execution detected.', [
        'signal' => 'query',
        'duration_ms' => 1234,
        'sql' => 'private-query',
    ]))->toBe(['Operational slow execution detected.', ['signal' => 'query', 'duration_ms' => 1234]])
        ->and(ProductionDiagnostic::sanitize('Operational slow execution detected.', [
            'signal' => 'private',
            'duration_ms' => 3600001,
        ]))->toBe(['Operational slow execution detected.', []])
        ->and(ProductionDiagnostic::sanitize('Operational health check requires attention.', [
            'check' => 'database',
            'state' => 'unavailable',
            'exception' => 'private-detail',
        ]))->toBe(['Operational health check requires attention.', ['check' => 'database', 'state' => 'unavailable']]);
});

it('keeps malformed thresholds bounded without silently accepting unsafe values', function (): void {
    config(['operations.queue_backlog_threshold' => '99999999999']);

    expect(app(OperationalSignals::class)->threshold('queue_backlog_threshold', 100, 1, 1000))->toBe(100);
});

it('records a scheduler invocation without requiring a due task', function (): void {
    $this->travelTo(now()->setTime(12, 1));

    $this->artisan('schedule:run')->assertSuccessful();

    expect(app(OperationalSignals::class)->freshness('scheduler', 180))->toBe('healthy');
});
