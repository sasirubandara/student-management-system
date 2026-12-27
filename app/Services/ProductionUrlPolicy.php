<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class ProductionUrlPolicy
{
    public function __construct(
        private readonly Repository $config,
        private readonly TransportTrustConfiguration $transport,
    ) {}

    public function isProduction(): bool
    {
        return $this->config->get('app.env') === 'production';
    }

    public function reset(): void
    {
        URL::useOrigin(null);
        URL::forceScheme(null);
    }

    public function configure(Request $request): void
    {
        if (! $this->isProduction() || $request->isSecure()) {
            return;
        }

        $origin = $this->transport->canonicalUrl();

        abort_if($origin === null, 400);

        // Only generated URLs use the verified HTTPS origin. Never change
        // the request's actual security state or its signature input.
        URL::useOrigin($origin);
        URL::forceHttps();
    }

    /**
     * Resolve a stored authentication destination without allowing a downgrade
     * or an external redirect. The original path and query are preserved.
     */
    public function secureIntendedDestination(mixed $destination): ?string
    {
        if (
            ! is_string($destination)
            || preg_match('/[\x00-\x20\x7f]/', $destination) !== 0
            || str_contains($destination, '\\')
            || filter_var($destination, FILTER_VALIDATE_URL) === false
        ) {
            return null;
        }

        $parts = parse_url($destination);

        if (
            ! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host'])
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
            || array_key_exists('fragment', $parts)
        ) {
            return null;
        }

        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        if (! $this->transport->allowsAuthority($host.$port)) {
            return null;
        }

        $origin = strtolower($parts['scheme']) === 'https'
            ? 'https://'.$host.($port === ':443' ? '' : $port)
            : $this->transport->canonicalOrigin();

        if ($origin === null) {
            return null;
        }

        return $origin.($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
