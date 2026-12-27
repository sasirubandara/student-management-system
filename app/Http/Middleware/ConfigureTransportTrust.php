<?php

namespace App\Http\Middleware;

use App\Services\TransportTrustConfiguration;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

class ConfigureTransportTrust
{
    public const REJECTED_ATTRIBUTE = 'security.transport.rejected';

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

        // Reset request-specific URL overrides before evaluating the new request.
        URL::useOrigin(null);
        URL::forceScheme(null);

        // Exception responses must not advertise HSTS for rejected transport.
        $request->attributes->set(self::REJECTED_ATTRIBUTE, true);

        if (config('app.env') === 'production') {
            $hosts = $request->headers->all('host');

            // Validate the actual authority before routing or URL generation.
            // Forwarded host, port and prefix are deliberately never trusted.
            abort_unless(
                count($hosts) === 1 && is_string($hosts[0]) && $this->transport->allowsAuthority($hosts[0]),
                400,
            );
        }

        abort_unless($this->normalizeForwardedProtocol($request), 400);

        if (config('app.env') === 'production' && ! $request->isSecure()) {
            // Only generated URLs use the verified HTTPS origin. Never change
            // the request's actual security state or its signature input.
            $origin = $this->transport->canonicalUrl();

            abort_if($origin === null, 400);

            URL::useOrigin($origin);
            URL::forceHttps();
        }

        $request->attributes->remove(self::REJECTED_ATTRIBUTE);

        return $next($request);
    }

    private function normalizeForwardedProtocol(Request $request): bool
    {
        if (! $request->isFromTrustedProxy() || ! $request->headers->has('x-forwarded-proto')) {
            return true;
        }

        $values = $request->headers->all('x-forwarded-proto');

        if (count($values) !== 1 || ! is_string($values[0])) {
            return false;
        }

        // The trusted edge must provide one explicit protocol, not an
        // ambiguous chain or an implementation-specific truthy value.
        $protocol = strtolower(trim($values[0], " \t"));

        if (! in_array($protocol, ['http', 'https'], true)) {
            return false;
        }

        $request->headers->set('x-forwarded-proto', $protocol);

        return true;
    }
}
