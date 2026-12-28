<?php

namespace App\Logging;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\Logger;
use Psr\Log\LoggerInterface;
use Throwable;

class ConfidentialLogger extends Logger
{
    public function __construct(
        LoggerInterface $logger,
        ?Dispatcher $dispatcher,
        private readonly Repository $config,
        private readonly ProductionDiagnosticFallback $fallback,
        private readonly DiagnosticWriteGuard $guard,
    ) {
        parent::__construct($logger, $dispatcher);
    }

    protected function writeLog($level, $message, $context): void
    {
        if ($this->config->get('app.env') !== 'production') {
            parent::writeLog($level, $message, $context);

            return;
        }

        // Sanitize before formatting, context merging, sinks or listeners.
        $level = ProductionDiagnostic::level($level);
        [$message, $context] = ProductionDiagnostic::sanitize($message, $context);

        if (! $this->guard->enter()) {
            $this->fallback->write($level, $message, $context);

            return;
        }

        try {
            try {
                if (method_exists($this->logger, 'isHandling') && ! $this->logger->isHandling($level)) {
                    return;
                }

                $this->logger->log($level, $message, $context);
            } catch (Throwable) {
                $this->fallback->write($level, $message, $context);

                return;
            }

            // A listener failure must not duplicate an already-written record.
            try {
                $this->fireLogEvent($level, $message, $context);
            } catch (Throwable) {
                $this->fallback->write($level, ProductionDiagnostic::LISTENER_FAILURE);
            }
        } finally {
            $this->guard->leave();
        }
    }
}
