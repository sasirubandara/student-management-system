<?php

namespace App\Http\Middleware;

use App\Services\CspPolicyConfiguration;
use App\Services\HstsPolicyConfiguration;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SecurityHeaders
{
    public function __construct(
        private readonly HstsPolicyConfiguration $hsts,
        private readonly CspPolicyConfiguration $csp,
    ) {}

    /**
     * Apply the application's HTTP security header baseline.
     */
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $response = $next($request);

        return $this->apply($request, $response);
    }

    /**
     * Apply security headers without modifying the response body or status.
     */
    public function apply(
        Request $request,
        Response $response
    ): Response {
        $headers = [
            'X-Content-Type-Options' => config(
                'security.headers.content_type_options',
                'nosniff'
            ),

            'X-Frame-Options' => config(
                'security.headers.frame_options',
                'DENY'
            ),

            'Referrer-Policy' => config(
                'security.headers.referrer_policy',
                'strict-origin-when-cross-origin'
            ),

            'Permissions-Policy' => config(
                'security.headers.permissions_policy',
                'camera=(), microphone=(), geolocation=()'
            ),
        ];

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        $this->applyHsts($request, $response);

        $this->applyCsp($response);

        $this->applySensitiveResponseCachePolicy(
            $request,
            $response
        );

        return $response;
    }

    /**
     * Apply HSTS only when explicitly enabled and HTTPS is detected.
     */
    private function applyHsts(
        Request $request,
        Response $response
    ): void {
        $policy = $this->hsts->headerValue();

        if (
            $policy === null
            || $request->attributes->get(ConfigureTransportTrust::REJECTED_ATTRIBUTE, false)
            || ! $request->isSecure()
        ) {
            $response->headers->remove('Strict-Transport-Security');

            return;
        }

        $response->headers->set('Strict-Transport-Security', $policy);
    }

    /**
     * Retain report-only compatibility and enforce only on browser HTML.
     */
    private function applyCsp(Response $response): void
    {
        $reportOnly = $this->csp->reportOnlyHeader();

        if ($reportOnly !== null) {
            $response->headers->set('Content-Security-Policy-Report-Only', $reportOnly);
        }

        $policy = $this->csp->enforcedHeader();
        $mediaType = strtolower(trim(explode(';', $response->headers->get('Content-Type') ?? '')[0]));

        if ($policy === null
            || $mediaType !== 'text/html'
            || $response->isRedirection()
            || $response->isEmpty()
            || $response instanceof StreamedResponse
            || $response instanceof BinaryFileResponse
            || $response->headers->has('Content-Disposition')) {
            return;
        }

        $response->headers->set('Content-Security-Policy', $policy);
    }

    /**
     * Prevent HTTP caching of sensitive web and API responses.
     */
    private function applySensitiveResponseCachePolicy(
        Request $request,
        Response $response
    ): void {
        // Routing errors can reach the exception responder without a matched route.
        if ($request->is('api/v1', 'api/v1/*')) {
            $response->headers->set('Cache-Control', 'private, no-store');

            return;
        }

        $route = $request->route();

        if (! $route instanceof Route) {
            return;
        }

        if ($request->is('api', 'api/*')) {
            return;
        }

        $isAuthenticationRoute = $route->named(
            'login',
            'login.store',
            'logout'
        );

        $isProtectedRoute = in_array(
            'auth',
            $route->gatherMiddleware(),
            true
        );

        if (! $isAuthenticationRoute && ! $isProtectedRoute) {
            return;
        }

        $response->headers->removeCacheControlDirective('public');

        $response->headers->removeCacheControlDirective('s-maxage');

        $response->headers->addCacheControlDirective('private');

        $response->headers->addCacheControlDirective('no-store');
    }
}
