<?php

namespace App\Services;

use Closure;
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
        return $this->validatedList(
            $this->config->get('security.transport.trusted_proxies', []),
            $this->validProxy(...),
        );
    }

    /**
     * @return list<string>|null
     */
    public function trustedHosts(): ?array
    {
        $hosts = $this->validatedList(
            $this->config->get('security.transport.trusted_hosts', []),
            $this->validHostname(...),
        );

        return $hosts === null ? null : array_map(strtolower(...), $hosts);
    }

    public function canonicalHost(): ?string
    {
        return $this->validatedApplicationUrl()['host'] ?? null;
    }

    public function canonicalUrl(): ?string
    {
        $parts = $this->validatedApplicationUrl();

        if ($parts === null) {
            return null;
        }

        return $this->formatOrigin($parts).($parts['path'] ?? '');
    }

    public function canonicalOrigin(): ?string
    {
        $parts = $this->validatedApplicationUrl();

        return $parts === null ? null : $this->formatOrigin($parts);
    }

    /**
     * @param  array<string, mixed>  $parts
     */
    private function formatOrigin(array $parts): string
    {
        // Omit the default HTTPS port to preserve absolute signed URL checks.
        $port = isset($parts['port']) && $parts['port'] !== 443 ? ':'.$parts['port'] : '';

        return 'https://'.$parts['host'].$port;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validatedApplicationUrl(): ?array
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
            || (isset($parts['port']) && $parts['port'] < 1)
        ) {
            return null;
        }

        $host = strtolower($parts['host']);

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            if (filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }
        } elseif (! $this->validHostname($host)) {
            return null;
        }

        $parts['host'] = $host;

        return $parts;
    }

    /**
     * Match a literal production host, with an optional valid explicit port.
     * A malformed canonical URL prevents all production authorities from being accepted.
     */
    public function allowsAuthority(string $authority): bool
    {
        $canonical = $this->canonicalHost();

        if ($canonical === null) {
            return false;
        }

        $authority = strtolower($authority);

        foreach ([$canonical, ...($this->trustedHosts() ?? [])] as $host) {
            if ($authority === $host) {
                return true;
            }

            if (! str_starts_with($authority, $host.':')) {
                continue;
            }

            $port = substr($authority, strlen($host) + 1);

            if (
                preg_match('/\A[0-9]{1,5}\z/', $port) === 1
                && (int) $port >= 1
                && (int) $port <= 65535
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Closure(string): bool  $valid
     * @return list<string>|null
     */
    private function validatedList(mixed $values, Closure $valid): ?array
    {
        if (! is_array($values) || ! array_is_list($values)) {
            return null;
        }

        foreach ($values as $value) {
            if (! is_string($value) || ! $valid($value)) {
                return null;
            }
        }

        return $values;
    }

    private function validProxy(string $proxy): bool
    {
        if (preg_match('/\A[0-9a-f:.\/]+\z/i', $proxy) !== 1) {
            return false;
        }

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
        return preg_match('/\A[a-z0-9.-]+\z/i', $host) === 1
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}
