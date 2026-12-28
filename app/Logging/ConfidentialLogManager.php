<?php

namespace App\Logging;

use Illuminate\Contracts\Log\ContextLogProcessor;
use Illuminate\Log\LogManager;
use Monolog\Handler\StreamHandler;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

class ConfidentialLogManager extends LogManager
{
    protected function get($name, ?array $config = null)
    {
        try {
            if (isset($this->channels[$name])) {
                return $this->channels[$name];
            }

            $logger = $this->tap($name, $this->wrap($this->resolve($name, $config)))
                ->withContext($this->sharedContext);

            if (method_exists($logger->getLogger(), 'pushProcessor')) {
                // Check the environment at write time: cached channels must not
                // reintroduce Laravel's ambient Context data in production.
                $logger->pushProcessor(fn (LogRecord $record): LogRecord => $this->isProduction()
                    ? $record
                    : ($this->app->make(ContextLogProcessor::class))($record));
            }

            return $this->channels[$name] = $logger;
        } catch (Throwable $exception) {
            if (! $this->isProduction()) {
                return tap($this->createEmergencyLogger(), function ($logger) use ($exception): void {
                    $logger->emergency(ProductionDiagnostic::CHANNEL_FAILURE, ['exception' => $exception]);
                });
            }

            $this->writeFallback('emergency', ProductionDiagnostic::CHANNEL_FAILURE, []);

            return $this->wrap($this->fallbackLogger());
        }
    }

    public function stack(array $channels, $channel = null)
    {
        try {
            return $this->wrap($this->createStackDriver(['channels' => $channels, 'name' => $channel]))
                ->withContext($this->sharedContext);
        } catch (Throwable $exception) {
            if (! $this->isProduction()) {
                throw $exception;
            }

            $this->writeFallback('emergency', ProductionDiagnostic::CHANNEL_FAILURE, []);

            return $this->wrap($this->fallbackLogger());
        }
    }

    private function wrap(LoggerInterface $logger): ConfidentialLogger
    {
        return new ConfidentialLogger(
            $logger,
            $this->app['events'],
            $this->app['config'],
            $this->writeFallback(...),
        );
    }

    private function isProduction(): bool
    {
        return $this->app['config']->get('app.env') === 'production';
    }

    private function emergencySink(): LoggerInterface
    {
        $config = $this->configurationFor('emergency');

        $handler = new StreamHandler(
            $config['path'] ?? $this->app->storagePath().'/logs/laravel.log',
            $this->level(['level' => 'debug']),
            true,
            0600,
            true,
        );

        return new Monolog('laravel', $this->prepareHandlers([$handler]));
    }

    private function fallbackLogger(): LoggerInterface
    {
        try {
            return $this->emergencySink();
        } catch (Throwable) {
            $this->lastResort();

            return new NullLogger;
        }
    }

    private function writeFallback($level, string $message, array $context): void
    {
        try {
            [$message, $context] = ProductionDiagnostic::sanitize($message, $context);

            // Bypass application logging, configured processors and listeners.
            // Never forward the transport's own throwable or its configuration.
            $logger = $this->emergencySink();
            $logger->log($level, $message, $context);
        } catch (Throwable) {
            $this->lastResort();
        }
    }

    private function lastResort(): void
    {
        try {
            error_log(ProductionDiagnostic::SINK_FAILURE);
        } catch (Throwable) {
            // Diagnostics must never replace the original application outcome.
        }
    }
}
