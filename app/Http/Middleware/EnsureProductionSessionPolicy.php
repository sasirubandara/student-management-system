<?php

namespace App\Http\Middleware;

use App\Services\ProductionSessionConfiguration;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class EnsureProductionSessionPolicy
{
    public function __construct(private readonly ProductionSessionConfiguration $session) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->session->isProduction() && $this->session->violations() !== []) {
            $headers = ['Cache-Control' => 'private, no-store'];

            // Laravel's response factory can eagerly resolve the session driver.
            return $request->expectsJson()
                ? new JsonResponse(['message' => 'Service Unavailable.'], 503, $headers)
                : new Response('Service Unavailable.', 503, $headers);
        }

        return $next($request);
    }
}
