<?php

namespace App\Http\Middleware;

use App\Services\TransportTrustConfiguration;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ConfigureTransportTrust
{
    public function __construct(private readonly TransportTrustConfiguration $transport) {}

    public function handle(Request $request, Closure $next): Response
    {
        // HttpFoundation stores trust globally. Replace it for every request,
        // including when an allowlist is removed or becomes invalid.
        Request::setTrustedProxies(
            $this->transport->trustedProxies() ?? [],
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );

        Request::setTrustedHosts([]);

        if (config('app.env') === 'production') {
            $canonical = $this->transport->canonicalHost();
            $aliases = $this->transport->trustedHosts() ?? [];

            // Validate the actual Host header before routing or URL generation.
            // Forwarded host, port and prefix are deliberately never trusted.
            abort_if(
                $canonical === null
                    || ! in_array($request->getHost(), [$canonical, ...$aliases], true),
                400,
            );
        }

        return $next($request);
    }
}
