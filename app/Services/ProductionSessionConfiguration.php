<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;

class ProductionSessionConfiguration
{
    public function __construct(
        private readonly Repository $config,
        private readonly TransportTrustConfiguration $transport,
    ) {}

    public function isProduction(): bool
    {
        return $this->config->get('app.env') === 'production';
    }

    /**
     * Validate resolved configuration without changing it or exposing its values.
     *
     * @return array<string, string>
     */
    public function violations(): array
    {
        $violations = [];

        if ($this->config->get('session.driver') !== 'database') {
            $violations['SESSION_DRIVER'] = 'Use database sessions to support account-wide session revocation.';
        }

        if ($this->config->get('session.encrypt') !== true) {
            $violations['SESSION_ENCRYPT'] = 'Enable session payload encryption.';
        }

        if ($this->config->get('session.secure') !== true) {
            $violations['SESSION_SECURE_COOKIE'] = 'Require secure session cookies.';
        }

        if ($this->config->get('session.http_only') !== true) {
            $violations['SESSION_HTTP_ONLY'] = 'Require HttpOnly session cookies.';
        }

        if (! in_array($this->config->get('session.same_site'), ['lax', 'strict'], true)) {
            $violations['SESSION_SAME_SITE'] = 'Use a lax or strict same-site cookie policy.';
        }

        if ($this->config->get('session.domain') !== null) {
            $violations['SESSION_DOMAIN'] = 'Use host-only session cookies.';
        }

        if (! $this->validPath($this->config->get('session.path'))) {
            $violations['SESSION_PATH'] = 'Use the root path or the configured application base path.';
        }

        if (! $this->validCookieName($this->config->get('session.cookie'))) {
            $violations['SESSION_COOKIE'] = 'Use a distinct valid session cookie name compatible with its cookie attributes.';
        }

        if ($this->config->get('session.partitioned') !== false) {
            $violations['SESSION_PARTITIONED_COOKIE'] = 'Disable partitioned session cookies.';
        }

        if (! is_bool($this->config->get('session.expire_on_close'))) {
            $violations['SESSION_EXPIRE_ON_CLOSE'] = 'Configure browser-close expiration as a boolean.';
        }

        if (! $this->validLifetime($this->config->get('session.lifetime'))) {
            $violations['SESSION_LIFETIME'] = 'Configure an idle session lifetime of 1 to 120 whole minutes.';
        }

        return $violations;
    }

    private function validLifetime(mixed $lifetime): bool
    {
        if (is_string($lifetime) && preg_match('/\A[1-9][0-9]{0,2}\z/', $lifetime) === 1) {
            $lifetime = (int) $lifetime;
        }

        return is_int($lifetime) && $lifetime >= 1 && $lifetime <= 120;
    }

    private function validPath(mixed $path): bool
    {
        if ($path === '/') {
            return true;
        }

        // A trailing slash would exclude the application's exact base URL.
        if (
            ! is_string($path)
            || preg_match('#\A/(?:[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*)\z#', $path) !== 1
            || in_array('.', explode('/', $path), true)
            || in_array('..', explode('/', $path), true)
        ) {
            return false;
        }

        $url = $this->transport->canonicalUrl();

        return $url !== null
            && $path === rtrim(parse_url($url, PHP_URL_PATH) ?? '', '/');
    }

    private function validCookieName(mixed $name): bool
    {
        if (
            ! is_string($name)
            || preg_match('/\A[A-Za-z0-9._-]+\z/', $name) !== 1
            || strcasecmp($name, 'XSRF-TOKEN') === 0
            || str_starts_with(strtolower($name), 'remember_')
        ) {
            return false;
        }

        if (str_starts_with(strtolower($name), '__host-')) {
            return $this->config->get('session.path') === '/'
                && $this->config->get('session.secure') === true
                && $this->config->get('session.domain') === null;
        }

        return true;
    }
}
