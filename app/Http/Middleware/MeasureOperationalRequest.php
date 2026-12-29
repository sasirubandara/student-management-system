<?php

namespace App\Http\Middleware;

use App\Services\Operations\OperationalSignals;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class MeasureOperationalRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('operations.enabled') !== true) {
            return $next($request);
        }

        $start = hrtime(true);

        try {
            return $next($request);
        } finally {
            try {
                app(OperationalSignals::class)->slow('request', (hrtime(true) - $start) / 1000000);
            } catch (Throwable) {
                // Metrics are independent of the response and exception lifecycle.
            }
        }
    }
}
