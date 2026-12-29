<?php

// Resolve the environment values before configuration caching. Preserve malformed
// entries for the preflight and request-time validation instead of silently dropping them.
$allowlist = static function (mixed $value): mixed {
    if (! is_string($value)) {
        return $value;
    }

    return trim($value, " \t") === ''
        ? []
        : array_map(static fn (string $entry): string => trim($entry, " \t"), explode(',', $value));
};

return [

    'transport' => [
        'trusted_proxies' => $allowlist(env('SECURITY_TRUSTED_PROXIES', '')),
        'trusted_hosts' => $allowlist(env('SECURITY_TRUSTED_HOSTS', '')),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP Security Headers
    |--------------------------------------------------------------------------
    |
    | These settings define the application's browser security baseline.
    | HTTPS-specific policies remain opt-in until the deployment environment
    | has been configured and verified.
    |
    */

    'headers' => [

        'content_type_options' => 'nosniff',

        'frame_options' => 'DENY',

        'referrer_policy' => 'strict-origin-when-cross-origin',

        'permissions_policy' => 'camera=(), microphone=(), geolocation=()',

        /*
        |--------------------------------------------------------------------------
        | HTTP Strict Transport Security
        |--------------------------------------------------------------------------
        */

        'hsts' => [
            'enabled' => env('SECURITY_HSTS_ENABLED', false),

            // Validate the original value before converting it to an integer.
            'max_age' => env(
                'SECURITY_HSTS_MAX_AGE',
                31536000
            ),

            'include_subdomains' => env(
                'SECURITY_HSTS_INCLUDE_SUBDOMAINS',
                false
            ),
        ],

        /*
        |--------------------------------------------------------------------------
        | Content Security Policy
        |--------------------------------------------------------------------------
        |
        | Report-only mode allows browser compatibility evaluation without
        | blocking existing frontend resources. The fixed enforcement profile is
        | separately opt-in; use a production asset build before activation.
        |
        */

        'csp' => [
            'report_only' => env('SECURITY_CSP_REPORT_ONLY'),
            'enforce_enabled' => env('SECURITY_CSP_ENFORCE_ENABLED', false),
        ],

    ],

];
