<?php

use App\Models\AuditLog;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\LogRecord;
use Psr\Log\LogLevel;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(function (): void {
    $this->diagnosticDirectory = sys_get_temp_dir().'/sms-diagnostic-'.Str::uuid();
    File::ensureDirectoryExists($this->diagnosticDirectory);
    $this->diagnosticFile = $this->diagnosticDirectory.'/application.log';
    $this->emergencyDiagnosticFile = $this->diagnosticDirectory.'/emergency.log';

    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.url' => 'https://diagnostic-verification.example.test',
        'security.transport.trusted_hosts' => [],
        'security.transport.trusted_proxies' => [],
        'logging.default' => 'single',
        'logging.channels.single.path' => $this->diagnosticFile,
        'logging.channels.single.level' => 'debug',
        'logging.channels.stack.channels' => ['single'],
        'logging.channels.emergency.path' => $this->emergencyDiagnosticFile,
    ]);

    Log::forgetChannel('single');
    Log::forgetChannel('stack');
    Log::flushSharedContext();
    Context::flush();
});

afterEach(function (): void {
    Log::flushSharedContext();
    Context::flush();
    Log::forgetChannel('stack');
    Log::forgetChannel('ondemand');
    Log::forgetChannel('single');
    File::deleteDirectory($this->diagnosticDirectory);
});

function readProductionDiagnostic(string $path): string
{
    return is_file($path) ? File::get($path) : '';
}

function expectConfidentialProductionDiagnostic(string $log, string $level, string ...$markers): void
{
    expect($log)->not->toBeEmpty()
        ->toContain('.'.strtoupper($level).':')
        ->not->toContain('[stacktrace]', '"exception":', '"userId":');

    foreach ($markers as $marker) {
        expect($log)->not->toContain($marker);
    }
}

class ProductionDiagnosticContextProbe extends RuntimeException
{
    public static int $contextCalls = 0;

    public function context(): array
    {
        self::$contextCalls++;

        return ['authorization' => 'private-custom-context-marker', 'request' => ['password' => 'private-custom-password-marker']];
    }
}

class ProductionDiagnosticReporterProbe extends RuntimeException
{
    public static int $reportCalls = 0;

    public function report(): void
    {
        self::$reportCalls++;
        Log::error('private-custom-reporter-marker', ['exception' => $this]);
    }
}

class ProductionDiagnosticFailingHandler extends AbstractProcessingHandler
{
    public int $attempts = 0;

    protected function write(LogRecord $record): void
    {
        $this->attempts++;

        throw new RuntimeException('private-logging-outage-marker');
    }
}

function unavailableProductionDiagnosticSink(): ProductionDiagnosticFailingHandler
{
    $handler = new ProductionDiagnosticFailingHandler;
    Log::channel('single')->getLogger()->pushHandler($handler);

    return $handler;
}

it('records actionable production exception severity without raw messages queries traces or causes', function (string $type, bool $debug): void {
    config(['app.debug' => $debug]);

    $exception = match ($type) {
        'database' => new QueryException('private-db-connection-marker', 'select * from private_student_table_marker where email = ?', ['private-db-binding-marker'], new PDOException('private-db-driver-marker')),
        'nested' => new RuntimeException('private-outer-exception-marker', 0, new RuntimeException('private-inner-exception-marker')),
        default => new RuntimeException('private-runtime-exception-marker'),
    };

    report($exception);

    expectConfidentialProductionDiagnostic(
        readProductionDiagnostic($this->diagnosticFile),
        'error',
        'private-db-connection-marker',
        'private_student_table_marker',
        'private-db-binding-marker',
        'private-db-driver-marker',
        'private-outer-exception-marker',
        'private-inner-exception-marker',
        'private-runtime-exception-marker',
    );
})->with(['runtime', 'nested', 'database'])->with([true, false]);

it('reports unexpected HTTP failures without copying credentials or request metadata to operational diagnostics', function (): void {
    Route::post('/api/v1/diagnostic-probe', function (): never {
        throw new RuntimeException('private-http-exception-marker');
    });

    Log::shareContext([
        'authorization' => 'private-shared-authorization-marker',
        'email' => 'private-shared-email-marker',
        'request' => ['session' => 'private-shared-session-marker'],
    ]);
    Context::add('request_payload', ['token' => 'private-ambient-token-marker']);

    $this->withHeaders([
        'Authorization' => 'Bearer private-http-token-marker',
        'User-Agent' => 'private-http-agent-marker',
    ])->postJson('https://diagnostic-verification.example.test/api/v1/diagnostic-probe?secret=private-query-marker', [
        'password' => 'private-http-password-marker',
        'email' => 'private-http-email-marker',
    ])->assertInternalServerError()
        ->assertExactJson(['message' => 'Server Error']);

    expectConfidentialProductionDiagnostic(
        readProductionDiagnostic($this->diagnosticFile),
        'error',
        'private-http-exception-marker',
        'private-shared-authorization-marker',
        'private-shared-email-marker',
        'private-shared-session-marker',
        'private-ambient-token-marker',
        'private-http-token-marker',
        'private-http-agent-marker',
        'private-query-marker',
        'private-http-password-marker',
        'private-http-email-marker',
    );
});

it('does not evaluate custom exception context or forward its confidential fields in production', function (): void {
    ProductionDiagnosticContextProbe::$contextCalls = 0;

    report(new ProductionDiagnosticContextProbe('private-context-exception-marker'));

    expect(ProductionDiagnosticContextProbe::$contextCalls)->toBe(0);
    expectConfidentialProductionDiagnostic(readProductionDiagnostic($this->diagnosticFile), 'error', 'private-context-exception-marker', 'private-custom-context-marker', 'private-custom-password-marker');
});

it('does not allow exception-specific report methods to bypass the production diagnostic boundary', function (): void {
    ProductionDiagnosticReporterProbe::$reportCalls = 0;

    report(new ProductionDiagnosticReporterProbe('private-reporter-exception-marker'));

    expect(ProductionDiagnosticReporterProbe::$reportCalls)->toBe(0);
    expectConfidentialProductionDiagnostic(readProductionDiagnostic($this->diagnosticFile), 'error', 'private-reporter-exception-marker', 'private-custom-reporter-marker');
});

it('sanitizes arbitrary operational messages and nested context on Laravel-managed log channels', function (string $channel): void {
    $logger = match ($channel) {
        'named' => Log::channel('single'),
        'configured stack' => Log::channel('stack'),
        'dynamic stack' => Log::stack(['single']),
        'on demand' => Log::build(['driver' => 'single', 'path' => $this->diagnosticFile, 'level' => 'debug']),
        default => Log::driver(),
    };

    $logger->error("private-operational-message-marker\nprivate-log-injection-marker", [
        'credentials' => ['password' => 'private-operational-password-marker'],
        'api_token' => 'private-operational-token-marker',
        'exception' => new RuntimeException('private-operational-exception-marker'),
    ]);

    expectConfidentialProductionDiagnostic(readProductionDiagnostic($this->diagnosticFile), 'error', 'private-operational-message-marker', 'private-log-injection-marker', 'private-operational-password-marker', 'private-operational-token-marker', 'private-operational-exception-marker');
})->with(['default', 'named', 'configured stack', 'dynamic stack', 'on demand']);

it('preserves approved operational messages and bounded report identifiers while removing unrelated private context', function (): void {
    Log::warning('Report export cleanup failed.', [
        'report_export_request_id' => 42,
        'storage_path' => 'private-report-path-marker',
        'exception' => new RuntimeException('private-report-exception-marker'),
        'filters' => ['student_name' => 'private-report-student-marker'],
    ]);

    $log = readProductionDiagnostic($this->diagnosticFile);

    expect($log)->toContain('Report export cleanup failed.', '"report_export_request_id":42');
    expectConfidentialProductionDiagnostic($log, 'warning', 'private-report-path-marker', 'private-report-exception-marker', 'private-report-student-marker');
});

it('preserves approved authentication diagnostic metadata but rejects unbounded context values', function (): void {
    Log::warning('Authentication rate limiter unavailable.', [
        'limiter' => 'api-token',
        'stage' => 'admission',
        'connection' => 'private-limiter-connection-marker',
        'cache_key' => 'private-limiter-key-marker',
    ]);

    Log::warning('Authentication rate limiter unavailable.', [
        'limiter' => 'private-unverified-limiter-marker',
        'stage' => 'private-unverified-stage-marker',
    ]);

    $log = readProductionDiagnostic($this->diagnosticFile);

    expect($log)->toContain('Authentication rate limiter unavailable.', '"limiter":"api-token"', '"stage":"admission"');
    expectConfidentialProductionDiagnostic($log, 'warning', 'private-limiter-connection-marker', 'private-limiter-key-marker', 'private-unverified-limiter-marker', 'private-unverified-stage-marker');
});

it('does not expose private diagnostics through log event listeners before sink formatting', function (): void {
    $events = [];

    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$events): void {
        $events[] = [$event->level, $event->message, $event->context];
    });

    Log::error('private-event-message-marker', [
        'authorization' => 'private-event-token-marker',
        'nested' => ['email' => 'private-event-email-marker'],
        'exception' => new RuntimeException('private-event-exception-marker'),
    ]);

    expect($events)->toHaveCount(1)
        ->and($events[0][0])->toBe('error')
        ->and($events[0][2])->not->toHaveKey('exception');

    $serialized = json_encode($events, JSON_PARTIAL_OUTPUT_ON_ERROR);

    expect($serialized)->toBeString()
        ->not->toContain('private-event-message-marker', 'private-event-token-marker', 'private-event-email-marker', 'private-event-exception-marker');
});

it('does not serialize arbitrary context objects while producing production diagnostics', function (): void {
    $object = new class implements JsonSerializable
    {
        public int $calls = 0;

        public function jsonSerialize(): mixed
        {
            $this->calls++;

            return ['value' => 'private-object-context-marker'];
        }
    };

    Log::error('private-object-message-marker', ['payload' => $object]);

    expect($object->calls)->toBe(0);
    expectConfidentialProductionDiagnostic(readProductionDiagnostic($this->diagnosticFile), 'error', 'private-object-message-marker', 'private-object-context-marker');
});

it('keeps fallback diagnostics confidential when a configured production log channel is invalid', function (): void {
    config(['logging.default' => 'private-invalid-log-channel-marker']);

    Log::error('private-fallback-message-marker', ['secret' => 'private-fallback-context-marker']);

    $log = readProductionDiagnostic($this->emergencyDiagnosticFile);

    expectConfidentialProductionDiagnostic($log, 'error', 'private-invalid-log-channel-marker', 'private-fallback-message-marker', 'private-fallback-context-marker');
});

it('contains diagnostic sink failures when reporting an exception directly', function (): void {
    $sink = unavailableProductionDiagnosticSink();
    $failure = null;

    try {
        report(new RuntimeException('private-direct-report-marker'));
    } catch (Throwable $exception) {
        $failure = $exception;
    }

    expect($sink->attempts)->toBeGreaterThan(0)
        ->and($failure)->toBeNull();
});

it('contains operational logger sink failures without interrupting application execution', function (): void {
    $sink = unavailableProductionDiagnosticSink();
    $failure = null;

    try {
        Log::warning('Report export cleanup failed.', ['report_export_request_id' => 42]);
    } catch (Throwable $exception) {
        $failure = $exception;
    }

    expect($sink->attempts)->toBeGreaterThan(0)
        ->and($failure)->toBeNull();
});

it('preserves the original confidential HTTP error response when diagnostics fail', function (): void {
    $sink = unavailableProductionDiagnosticSink();
    $response = null;
    $failure = null;

    Route::get('/api/v1/diagnostic-probe', function (): never {
        throw new RuntimeException('private-original-http-marker');
    });

    try {
        $response = $this->getJson('https://diagnostic-verification.example.test/api/v1/diagnostic-probe');
    } catch (Throwable $exception) {
        $failure = $exception;
    }

    expect($sink->attempts)->toBeGreaterThan(0)
        ->and($failure)->toBeNull()
        ->and($response)->not->toBeNull();

    $response->assertInternalServerError()
        ->assertExactJson(['message' => 'Server Error'])
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertDontSee('private-logging-outage-marker')
        ->assertDontSee('private-original-http-marker');
});

it('preserves native nonproduction diagnostic details', function (string $environment): void {
    config(['app.env' => $environment]);

    report(new RuntimeException('synthetic-development-exception-marker'));
    Log::error('synthetic-development-log-marker', ['detail' => 'synthetic-development-context-marker']);

    expect(readProductionDiagnostic($this->diagnosticFile))->toContain('synthetic-development-exception-marker', 'synthetic-development-log-marker', 'synthetic-development-context-marker');
})->with(['local', 'testing']);

it('continues ignoring ordinary validation authentication and not found exceptions', function (): void {
    report(ValidationException::withMessages(['email' => ['private-validation-marker']]));
    report(new AuthenticationException('private-authentication-marker'));
    report(new NotFoundHttpException('private-not-found-marker'));

    expect(readProductionDiagnostic($this->diagnosticFile))->toBe('');
});

it('preserves existing safe application warnings without creating audit records', function (): void {
    $auditCount = AuditLog::query()->count();

    Log::warning('Unable to record an API authentication event.');
    Log::warning('Report export cleanup failed.', ['report_export_request_id' => 42]);

    $log = readProductionDiagnostic($this->diagnosticFile);

    expect($log)->toContain('Unable to record an API authentication event.', 'Report export cleanup failed.', '"report_export_request_id":42')
        ->and(AuditLog::query()->count())->toBe($auditCount);
});

it('preserves explicitly configured report severity without exposing exception details', function (): void {
    app(ExceptionHandler::class)->level(RuntimeException::class, LogLevel::WARNING);

    report(new RuntimeException('private-warning-exception-marker'));

    expectConfidentialProductionDiagnostic(readProductionDiagnostic($this->diagnosticFile), 'warning', 'private-warning-exception-marker');
});
