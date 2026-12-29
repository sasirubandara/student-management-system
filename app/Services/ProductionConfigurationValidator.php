<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Encryption\Encrypter;

class ProductionConfigurationValidator
{
    public function __construct(
        private readonly Repository $config,
        private readonly TransportTrustConfiguration $transport,
        private readonly HstsPolicyConfiguration $hsts,
        private readonly CspPolicyConfiguration $csp,
        private readonly ProductionSessionConfiguration $session,
        private readonly ProductionDatabaseConfiguration $database,
        private readonly ProductionCacheConfiguration $cache,
        private readonly ProductionQueueConfiguration $queue,
        private readonly ProductionPrivateStorageConfiguration $storage,
    ) {}

    public function isProduction(): bool
    {
        return $this->config->get('app.env') === 'production';
    }

    /**
     * Return only fixed setting labels and remediation messages.
     *
     * This check examines resolved configuration without contacting external
     * services, changing application state or exposing configuration values.
     *
     * @return array<string, string>
     */
    public function violations(): array
    {
        $violations = [];

        if ($this->config->get('app.debug') !== false) {
            $violations['APP_DEBUG'] = 'Disable application debugging in production.';
        }

        $cipher = $this->config->get('app.cipher');

        if (! $this->supportsCipher($cipher)) {
            $violations['APP_CIPHER'] = 'Configure a supported application encryption cipher.';
        } else {
            if (! $this->validKey($this->config->get('app.key'), $cipher)) {
                $violations['APP_KEY'] = 'Configure an application encryption key compatible with the cipher.';
            }

            if (! $this->validPreviousKeys($this->config->get('app.previous_keys', []), $cipher)) {
                $violations['APP_PREVIOUS_KEYS'] = 'Configure only valid previous encryption keys.';
            }
        }

        if ($this->transport->canonicalHost() === null) {
            $violations['APP_URL'] = 'Configure an absolute HTTPS application URL without credentials, a query or a fragment.';
        }

        if ($this->transport->trustedProxies() === null) {
            $violations['SECURITY_TRUSTED_PROXIES'] = 'Configure only explicit IP addresses and non-blanket CIDR ranges.';
        }

        if ($this->transport->trustedHosts() === null) {
            $violations['SECURITY_TRUSTED_HOSTS'] = 'Configure only literal hostname aliases.';
        }

        return [...$violations, ...$this->hsts->violations(), ...$this->csp->violations(), ...$this->session->violations(), ...$this->database->violations(), ...$this->cache->violations(), ...$this->queue->violations(), ...$this->storage->violations()];
    }

    private function supportsCipher(mixed $cipher): bool
    {
        return is_string($cipher)
            && (Encrypter::supported(str_repeat("\0", 16), $cipher)
                || Encrypter::supported(str_repeat("\0", 32), $cipher));
    }

    private function validKey(mixed $key, string $cipher): bool
    {
        if (! is_string($key) || trim($key) === '') {
            return false;
        }

        if (str_starts_with($key, 'base64:')) {
            $encoded = substr($key, 7);
            $decoded = base64_decode($encoded, true);

            // Laravel-generated keys use canonical padded base64.
            if ($decoded === false || base64_encode($decoded) !== $encoded) {
                return false;
            }

            $key = $decoded;
        }

        return trim($key) !== '' && Encrypter::supported($key, $cipher);
    }

    private function validPreviousKeys(mixed $keys, string $cipher): bool
    {
        if (! is_array($keys)) {
            return false;
        }

        foreach ($keys as $key) {
            if (! $this->validKey($key, $cipher)) {
                return false;
            }
        }

        return true;
    }
}
