<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;

class CspPolicyConfiguration
{
    public const POLICY = "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; object-src 'none'; frame-ancestors 'none'; frame-src 'none'";

    public function __construct(private readonly Repository $config) {}

    public function enforcedHeader(): ?string
    {
        return $this->config->get('security.headers.csp.enforce_enabled') === true
            ? self::POLICY
            : null;
    }

    public function reportOnlyHeader(): ?string
    {
        $value = $this->config->get('security.headers.csp.report_only');

        return is_string($value) && $this->validReportOnly($value) && trim($value) !== ''
            ? trim($value)
            : null;
    }

    /** @return array<string, string> */
    public function violations(): array
    {
        $violations = [];
        $value = $this->config->get('security.headers.csp.report_only');

        if (! is_bool($this->config->get('security.headers.csp.enforce_enabled'))) {
            $violations['SECURITY_CSP_ENFORCE_ENABLED'] = 'Configure an explicit boolean for CSP enforcement.';
        }

        if ($value !== null && (! is_string($value) || ! $this->validReportOnly($value))) {
            $violations['SECURITY_CSP_REPORT_ONLY'] = 'Configure a bounded single-line ASCII report-only policy.';
        }

        return $violations;
    }

    private function validReportOnly(string $value): bool
    {
        return strlen($value) <= 4096 && preg_match('/\A[\x20-\x7e]*\z/', $value) === 1;
    }
}
