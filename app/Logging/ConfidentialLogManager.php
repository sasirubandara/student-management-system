<?php

namespace App\Logging;

use Illuminate\Contracts\Log\ContextLogProcessor;
use Illuminate\Log\LogManager;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;
use Psr\Log\LoggerInterface;
use Throwable;

class ConfidentialLogManager extends LogManager
{
    private ?DiagnosticWriteGuard $guard = null;

    private array $resolving = [];

    protected function get($name, ?array $config = null)
    {
        if ($this->isProduction() && isset($this->resolving[$name])) {
            return $this->emergencyChannel();
        }

        $this->resolving[$name] = true;

        try {
            if (isset($this->channels[$name])) {
                return $this->channels[$name];
            }

            $logger = $this->tap($name, $this->wrap($this->resolve($name, $config)))
                ->withContext($this->sharedContext);

            if (method_exists($logger->getLogger(), 'pushProcessor')) {
                // Decide at write time even when a channel has been cached.
                $logger->pushProcessor(fn (LogRecord $record): LogRecord => $this->isProduction()
                    ? $record
                    : ($this->app->make(ContextLogProcessor::class))($record));
            }

            $this->protectProcessedRecords($logger->getLogger());

            return $this->channels[$name] = $logger;
        } catch (Throwable $exception) {
            if (! $this->isProduction()) {
                return tap($this->createEmergencyLogger(), function ($logger) use ($exception): void {
                    $logger->emergency(ProductionDiagnostic::CHANNEL_FAILURE, ['exception' => $exception]);
                });
            }

            return $this->emergencyChannel();
        } finally {
            unset($this->resolving[$name]);
        }
    }

    public function stack(array $channels, $channel = null)
    {
        try {
            $logger = $this->createStackDriver(['channels' => $channels, 'name' => $channel]);
            $this->protectProcessedRecords($logger);

            return $this->wrap($logger)->withContext($this->sharedContext);
        } catch (Throwable $exception) {
            if (! $this->isProduction()) {
                throw $exception;
            }

            return $this->emergencyChannel();
        }
    }

    private function protectProcessedRecords(LoggerInterface $logger): void
    {
        if (! $logger instanceof Monolog) {
            return;
        }

        // Monolog processors run in LIFO order. Put one privacy boundary
        // last, including after processors inherited from stacked channels.
        $processors = $logger->getProcessors();

        foreach ($processors as $processor) {
            $logger->popProcessor();
        }

        $logger->pushProcessor(new ConfidentialRecordProcessor($this->app['config']));

        foreach (array_reverse($processors) as $processor) {
            if (! $processor instanceof ConfidentialRecordProcessor) {
                $logger->pushProcessor($processor);
            }
        }
    }

    private function wrap(LoggerInterface $logger): ConfidentialLogger
    {
        return new ConfidentialLogger(
            $logger,
            $this->app['events'],
            $this->app['config'],
            $this->app->make(ProductionDiagnosticFallback::class),
            $this->guard ??= new DiagnosticWriteGuard,
        );
    }

    private function isProduction(): bool
    {
        return $this->app['config']->get('app.env') === 'production';
    }

    private function emergencyChannel(): ConfidentialLogger
    {
        $fallback = $this->app->make(ProductionDiagnosticFallback::class);
        $fallback->write('emergency', ProductionDiagnostic::CHANNEL_FAILURE);

        $logger = $fallback->logger();
        $this->protectProcessedRecords($logger);

        return $this->wrap($logger);
    }
}
