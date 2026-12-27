<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;

class TransportTrustConfiguration
{
    public function __construct(private readonly Repository $config) {}

    /**
     * A null result indicates an invalid allowlist, not blanket trust.
     *
     * @return list<string>|null
     */
    public function trustedProxies(): ?array
    {
        $proxies = $this->config->get('security.transport.trusted_proxies', []);

        if (! is_array($proxies) || ! array_is_list($proxies)) {
            return null;
        }

        foreach ($proxies as $proxy) {
            if (! is_string($proxy) || ! $this->validProxy($proxy)) {
                return null;
            }
        }

        return $proxies;
    }

    /**
     * @return list<string>|null
     */
    public function trustedHosts(): ?array
    {
        $hosts = $this->config->get('security.transport.trusted_hosts', []);

        if (! is_array($hosts) || ! array_is_list($hosts)) {
            return null;
        }

        foreach ($hosts as $host) {
            if (! is_string($host) || ! $this->validHostname($host)) {
                return null;
            }
        }

        return array_map(strtolower(...), $hosts);
    }

    public function canonicalHost(): ?string
    {
        $url = $this->config->get('app.url');

        if (
            ! is_string($url)
            || preg_match('/[\x00-\x20\x7f]/', $url) !== 0
            || str_contains($url, '\\')
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            return null;
        }

        $parts = parse_url($url);

        if (
            ! is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
        ) {
            return null;
        }

        return strtolower($parts['host']);
    }

    private function validProxy(string $proxy): bool
    {
        $parts = explode('/', $proxy);

        if (count($parts) === 1) {
            return filter_var($proxy, FILTER_VALIDATE_IP) !== false;
        }

        if (count($parts) !== 2) {
            return false;
        }

        [$address, $prefix] = $parts;

        if (preg_match('/\A[1-9][0-9]{0,2}\z/', $prefix) !== 1) {
            return false;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return (int) $prefix <= 32;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            && (int) $prefix <= 128;
    }

    private function validHostname(string $host): bool
    {
        return $host !== ''
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}
