<?php

namespace App\Logging;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\Logger;
use Psr\Log\LoggerInterface;
use Throwable;

class ConfidentialLogger extends Logger
{
    private bool $writing = false;

    public function __construct(
        LoggerInterface $logger,
        ?Dispatcher $dispatcher,
        private readonly Repository $config,
        private readonly Closure $fallback,
    ) {
        parent::__construct($logger, $dispatcher);
    }

    protected function writeLog($level, $message, $context): void
    {
        if ($this->config->get('app.env') !== 'production') {
            parent::writeLog($level, $message, $context);

            return;
        }

        // Do not format user-controlled objects or merge ambient/shared context.
        [$message, $context] = ProductionDiagnostic::sanitize($message, $context);

        if ($this->writing) {
            ($this->fallback)($level, $message, $context);

            return;
        }

        $this->writing = true;

        try {
            if (method_exists($this->logger, 'isHandling') && ! $this->logger->isHandling($level)) {
                return;
            }

            $this->logger->log($level, $message, $context);

            // Listeners must only observe the already-sanitized record.
            $this->fireLogEvent($level, $message, $context);
        } catch (Throwable) {
            ($this->fallback)($level, $message, $context);
        } finally {
            $this->writing = false;
        }
    }
}
