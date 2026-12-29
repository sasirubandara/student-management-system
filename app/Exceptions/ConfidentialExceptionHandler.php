<?php

namespace App\Exceptions;

use App\Logging\ProductionDiagnostic;
use App\Logging\ProductionDiagnosticFallback;
use App\Services\ProductionUrlPolicy;
use App\Services\ValidationFlashInput;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Validation\ValidationException;
use Psr\Log\LoggerInterface;
use Throwable;

class ConfidentialExceptionHandler extends Handler
{
    public function report(Throwable $e)
    {
        if (! $this->isProduction()) {
            parent::report($e);

            return;
        }

        try {
            parent::report($e);
        } catch (Throwable) {
            // A failed reporting policy must not replace the original error.
            $this->fallback('error', $e);
        }
    }

    public function contextForException(Throwable $e)
    {
        return $this->isProduction() ? $this->diagnosticContext($e) : parent::contextForException($e);
    }

    public function buildContextForException(Throwable $e)
    {
        return $this->isProduction() ? $this->diagnosticContext($e) : parent::buildContextForException($e);
    }

    protected function reportThrowable(Throwable $e): void
    {
        if (! $this->isProduction()) {
            parent::reportThrowable($e);

            return;
        }

        // Preserve Laravel's eligibility, duplicate tracking and severity.
        $this->reportedExceptionMap[$e] = true;
        $originallyReporting = $this->currentlyReporting;
        $this->currentlyReporting = $e;
        $level = 'error';

        try {
            $level = $this->mapLogLevel($e);
            $this->container->make(LoggerInterface::class)->log(
                $level,
                ProductionDiagnostic::EXCEPTION,
                $this->diagnosticContext($e),
            );
        } catch (Throwable) {
            $this->fallback($level, $e);
        } finally {
            $this->currentlyReporting = $originallyReporting;
        }
    }

    protected function invalid($request, ValidationException $exception)
    {
        if (! $this->isProduction()) {
            return parent::invalid($request, $exception);
        }

        $destination = $this->container->make(ProductionUrlPolicy::class)
            ->secureIntendedDestination($exception->redirectTo ?? url()->previous());

        // Keep normal same-application form recovery, but never send a
        // validation redirect to an untrusted Referer or arbitrary authority.
        $destination ??= route($request->user() ? 'dashboard' : 'login');

        return redirect($destination)
            ->withInput($this->container->make(ValidationFlashInput::class)->forRequest($request))
            ->withErrors($exception->errors(), $exception->errorBag);
    }

    private function isProduction(): bool
    {
        return ! $this->container->bound('config') || $this->container->make('config')->get('app.env') === 'production';
    }

    private function diagnosticContext(Throwable $e): array
    {
        return ['exception_category' => ProductionDiagnostic::exceptionCategory($e)];
    }

    private function fallback(mixed $level, Throwable $e): void
    {
        try {
            $this->container->make(ProductionDiagnosticFallback::class)->write(
                $level,
                ProductionDiagnostic::EXCEPTION,
                $this->diagnosticContext($e),
            );
        } catch (Throwable) {
            try {
                @error_log(ProductionDiagnostic::SINK_FAILURE);
            } catch (Throwable) {
                // Logging must not replace the application outcome.
            }
        }
    }
}
