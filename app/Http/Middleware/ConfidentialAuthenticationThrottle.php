<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Log;
use Throwable;

class ConfidentialAuthenticationThrottle extends ThrottleRequests
{
    public function __construct()
    {
        // Resolve the limiter inside the request boundary, not in the
        // container while the middleware pipeline is being constructed.
    }

    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
    {
        $arguments = array_slice(func_get_args(), 2);

        // Preserve the native behavior of non-production and unrelated limits.
        if (config('app.env') !== 'production' || ! in_array($maxAttempts, ['login', 'api-token'], true)) {
            $this->limiter = app(RateLimiter::class);

            return parent::handle($request, $next, ...$arguments);
        }

        $response = null;
        $downstreamFailure = null;

        try {
            $this->limiter = app(RateLimiter::class);

            return parent::handle($request, function ($request) use ($next, &$response, &$downstreamFailure) {
                try {
                    return $response = $next($request);
                } catch (Throwable $exception) {
                    $downstreamFailure = $exception;

                    throw $exception;
                }
            }, ...$arguments);
        } catch (ThrottleRequestsException|HttpResponseException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if ($exception === $downstreamFailure) {
                throw $exception;
            }

            $this->recordFailure($maxAttempts, $response === null ? 'admission' : 'response_headers');

            if ($response !== null) {
                // Authentication may already have committed a token or session.
                // Do not replace that response or advertise stale quota values.
                foreach (['X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $header) {
                    $response->headers->remove($header);
                }

                return $response;
            }

            $message = 'Authentication temporarily unavailable.';
            $headers = ['Cache-Control' => 'no-store, private'];

            return $request->is('api/*') || $request->expectsJson()
                ? response()->json(['message' => $message], 503, $headers)
                : response($message, 503, $headers);
        }
    }

    private function recordFailure(string $limiter, string $stage): void
    {
        try {
            // Do not attach the original exception, request, cache key, query
            // or connection configuration to a production failure diagnostic.
            Log::warning('Authentication rate limiter unavailable.', [
                'limiter' => $limiter,
                'stage' => $stage,
            ]);
        } catch (Throwable) {
            // A logging outage must not bypass throttling or replace a response.
        }
    }
}
