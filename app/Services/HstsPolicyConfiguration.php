<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;

class HstsPolicyConfiguration
{
    public function __construct(private readonly Repository $config) {}

    /**
     * @return array<string, string>
     */
    public function violations(): array
    {
        $policy = $this->resolvedPolicy();
        $violations = [];

        if ($policy['enabled'] === null) {
            $violations['SECURITY_HSTS_ENABLED'] = 'Configure an explicit boolean for HSTS activation.';
        }

        if ($policy['max_age'] === null) {
            $violations['SECURITY_HSTS_MAX_AGE'] = 'Configure a non-negative integer HSTS maximum age within the supported integer range.';
        }

        if ($policy['include_subdomains'] === null) {
            $violations['SECURITY_HSTS_INCLUDE_SUBDOMAINS'] = 'Configure an explicit boolean for HSTS subdomain protection.';
        }

        return $violations;
    }

    /**
     * A null result means the policy is disabled or invalid.
     * Transport eligibility is checked separately against the actual request.
     */
    public function headerValue(): ?string
    {
        $policy = $this->resolvedPolicy();

        if (
            $policy['enabled'] !== true
            || $policy['max_age'] === null
            || $policy['include_subdomains'] === null
        ) {
            return null;
        }

        return 'max-age='.$policy['max_age'].($policy['include_subdomains'] ? '; includeSubDomains' : '');
    }

    /**
     * @return array{enabled: bool|null, max_age: int|null, include_subdomains: bool|null}
     */
    private function resolvedPolicy(): array
    {
        $enabled = $this->config->get('security.headers.hsts.enabled');
        $subdomains = $this->config->get('security.headers.hsts.include_subdomains');

        return [
            'enabled' => is_bool($enabled) ? $enabled : null,
            'max_age' => $this->parseMaxAge($this->config->get('security.headers.hsts.max_age')),
            'include_subdomains' => is_bool($subdomains) ? $subdomains : null,
        ];
    }

    private function parseMaxAge(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        // Preserve explicit zero for a deliberate rollback. Reject partial
        // numbers, signs, fractional values and values beyond the integer range.
        if (! is_string($value) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) !== 1) {
            return null;
        }

        $age = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $age === false ? null : $age;
    }
}
