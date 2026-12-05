<?php

return [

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

            'max_age' => (int) env(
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
        | blocking existing frontend resources. Enforcement is intentionally
        | deferred until the frontend has been prepared and verified.
        |
        */

        'csp' => [
            'report_only' => env('SECURITY_CSP_REPORT_ONLY'),
        ],

    ],

];
