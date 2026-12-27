<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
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

        $this->applyReportOnlyCsp($response);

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
        if (
            $request->attributes->get(ConfigureTransportTrust::REJECTED_ATTRIBUTE, false)
            || ! config('security.headers.hsts.enabled', false)
            || ! $request->isSecure()
        ) {
            $response->headers->remove('Strict-Transport-Security');

            return;
        }

        $maxAge = max(
            0,
            (int) config(
                'security.headers.hsts.max_age',
                31536000
            )
        );

        $policy = 'max-age='.$maxAge;

        if (
            config(
                'security.headers.hsts.include_subdomains',
                false
            )
        ) {
            $policy .= '; includeSubDomains';
        }

        $response->headers->set(
            'Strict-Transport-Security',
            $policy
        );
    }

    /**
     * Apply an optional report-only Content Security Policy.
     */
    private function applyReportOnlyCsp(
        Response $response
    ): void {
        $policy = config('security.headers.csp.report_only');

        if (! is_string($policy) || trim($policy) === '') {
            return;
        }

        $response->headers->set(
            'Content-Security-Policy-Report-Only',
            trim($policy)
        );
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
