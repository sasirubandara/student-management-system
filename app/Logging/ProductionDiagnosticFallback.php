<?php

namespace App\Logging;

use Illuminate\Contracts\Foundation\Application;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger as Monolog;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

final class ProductionDiagnosticFallback
{
    private bool $writing = false;

    public function __construct(private readonly Application $app) {}

    public function logger(): LoggerInterface
    {
        try {
            return $this->sink();
        } catch (Throwable) {
            $this->lastResort();

            return new NullLogger;
        }
    }

    public function write(mixed $level, string $message, array $context = []): void
    {
        if ($this->writing) {
            return;
        }

        $this->writing = true;

        try {
            [$message, $context] = ProductionDiagnostic::sanitize($message, $context);
            $this->sink()->log(ProductionDiagnostic::level($level), $message, $context);
        } catch (Throwable) {
            $this->lastResort();
        } finally {
            $this->writing = false;
        }
    }

    private function sink(): LoggerInterface
    {
        $default = $this->app->storagePath().'/logs/emergency.log';
        $path = $this->app->bound('config')
            ? $this->app->make('config')->get('logging.channels.emergency.path', $default)
            : $default;

        // Emergency diagnostics must use a dedicated local filesystem path,
        // not a URL, stream wrapper, network share or relative destination.
        if (! is_string($path)
            || preg_match('/[\x00-\x1f\x7f]/', $path) !== 0
            || str_contains($path, '://')
            || str_starts_with($path, '//')
            || str_starts_with($path, '\\\\')
            || (! str_starts_with($path, '/') && preg_match('~^[A-Za-z]:[/\\\\]~', $path) !== 1)) {
            throw new RuntimeException(ProductionDiagnostic::SINK_FAILURE);
        }

        $handler = new StreamHandler($path, 'debug', true, 0600, true);
        $handler->setFormatter(new LineFormatter(null, 'Y-m-d H:i:s', false, true));

        return new Monolog('production', [$handler]);
    }

    private function lastResort(): void
    {
        try {
            @error_log(ProductionDiagnostic::SINK_FAILURE);
        } catch (Throwable) {
            // Never propagate an emergency transport failure.
        }
    }
}
