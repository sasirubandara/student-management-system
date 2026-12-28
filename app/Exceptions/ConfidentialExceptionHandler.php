<?php

namespace App\Exceptions;

use App\Logging\ProductionDiagnostic;
use Illuminate\Foundation\Exceptions\Handler;
use Psr\Log\LoggerInterface;
use Throwable;

class ConfidentialExceptionHandler extends Handler
{
    protected function reportThrowable(Throwable $e): void
    {
        if ($this->container->bound('config') && $this->container->make('config')->get('app.env') !== 'production') {
            parent::reportThrowable($e);

            return;
        }

        // Keep Laravel's report eligibility, duplicate tracking and severity,
        // but never invoke custom reporters or exception-context callbacks.
        $this->reportedExceptionMap[$e] = true;
        $originallyReporting = $this->currentlyReporting;
        $this->currentlyReporting = $e;

        try {
            $this->container->make(LoggerInterface::class)->log(
                $this->mapLogLevel($e),
                ProductionDiagnostic::EXCEPTION,
                ['exception_category' => ProductionDiagnostic::exceptionCategory($e)],
            );
        } catch (Throwable) {
            try {
                error_log(ProductionDiagnostic::SINK_FAILURE);
            } catch (Throwable) {
                // Reporting failure must not prevent the original response.
            }
        } finally {
            $this->currentlyReporting = $originallyReporting;
        }
    }
}
