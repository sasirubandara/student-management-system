<?php

namespace App\Logging;

use App\Services\Operations\OperationalSignals;
use Error;
use Illuminate\Database\QueryException;
use Monolog\Level;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ProductionDiagnostic
{
    public const EXCEPTION = 'Production exception reported.';

    public const OPERATIONAL = 'Production operational diagnostic.';

    public const CHANNEL_FAILURE = 'Unable to create configured logger. Using emergency logger.';

    public const LISTENER_FAILURE = 'Production diagnostic listener unavailable.';

    public const SINK_FAILURE = 'Production diagnostic transport unavailable.';

    private const REPORT_MESSAGES = [
        'Report export cleanup failed.',
        'Report export redispatch failed.',
        'Report export cleanup failed after generation error.',
        'Failed to clean up a report export file.',
    ];

    public static function sanitize(mixed $message, array $context): array
    {
        if (! is_string($message)) {
            return [self::OPERATIONAL, []];
        }

        if (in_array($message, self::REPORT_MESSAGES, true)) {
            return [$message, self::identifiers($context, ['report_export_request_id'])];
        }

        return match ($message) {
            self::EXCEPTION => [$message, self::choice($context, 'exception_category', ['database', 'http', 'runtime', 'error', 'unexpected'])],
            'Authentication rate limiter unavailable.' => [$message, [
                ...self::choice($context, 'limiter', ['login', 'api-token']),
                ...self::choice($context, 'stage', ['admission', 'response_headers']),
            ]],
            'Operational health check requires attention.' => [$message, [
                ...self::choice($context, 'check', OperationalSignals::CHECKS),
                ...self::choice($context, 'state', ['degraded', 'unavailable']),
            ]],
            'Operational slow execution detected.' => [$message, [
                ...self::choice($context, 'signal', ['request', 'query']),
                ...self::duration($context),
            ]],
            'Production scheduled task failed.' => [$message, self::choice($context, 'task', ['sanctum:prune-expired', 'reports:cleanup-exports', 'reports:redispatch-pending', 'scheduled task'])],
            'Student document upload cleanup failed.',
            'Student document file cleanup failed.' => [$message, []],
            'Private file access failed.',
            'Unable to record an API authentication event.',
            'Unable to record a web authentication event.',
            self::CHANNEL_FAILURE,
            self::SINK_FAILURE,
            self::LISTENER_FAILURE,
            self::OPERATIONAL => [$message, []],
            default => [self::OPERATIONAL, []],
        };
    }

    public static function level(mixed $level): string
    {
        if ($level instanceof Level) {
            return $level->toPsrLogLevel();
        }

        if (is_int($level)) {
            return Level::tryFrom($level)?->toPsrLogLevel() ?? 'error';
        }

        $level = is_string($level) ? strtolower($level) : null;

        return in_array($level, ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'], true)
            ? $level
            : 'error';
    }

    public static function exceptionCategory(Throwable $exception): string
    {
        return match (true) {
            $exception instanceof QueryException => 'database',
            $exception instanceof HttpExceptionInterface => 'http',
            $exception instanceof RuntimeException => 'runtime',
            $exception instanceof Error => 'error',
            default => 'unexpected',
        };
    }

    private static function duration(array $context): array
    {
        $duration = $context['duration_ms'] ?? null;

        return is_int($duration) && $duration >= 0 && $duration <= 3600000 ? ['duration_ms' => $duration] : [];
    }

    private static function identifiers(array $context, array $keys): array
    {
        $safe = [];

        foreach ($keys as $key) {
            $value = $context[$key] ?? null;

            if (is_int($value) && $value > 0) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }

    private static function choice(array $context, string $key, array $allowed): array
    {
        $value = $context[$key] ?? null;

        return is_string($value) && in_array($value, $allowed, true) ? [$key => $value] : [];
    }
}
