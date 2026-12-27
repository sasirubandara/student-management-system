<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;

class ProductionCsrfPolicy
{
    public function __construct(
        private readonly Repository $config,
        private readonly Encrypter $encrypter,
    ) {}

    public function isProduction(): bool
    {
        return $this->config->get('app.env') === 'production';
    }

    /**
     * Fetch metadata is supplementary evidence, never a substitute for a token.
     * Requests without browser metadata must still present a matching token.
     */
    public function allowsMutationOrigin(Request $request): bool
    {
        // Transport trust has already been evaluated by the global middleware.
        if (! $request->isSecure()) {
            return false;
        }

        $sites = $request->headers->all('sec-fetch-site');

        if ($sites !== [] && $sites !== ['same-origin']) {
            return false;
        }

        $origins = $request->headers->all('origin');

        if ($origins === []) {
            return true;
        }

        if (count($origins) !== 1 || ! is_string($origins[0])) {
            return false;
        }

        // Compare to the actual trusted request authority, not to a different
        // approved host alias or a URL generated for the canonical host.
        $host = strtolower($request->getHost());
        $port = (int) $request->getPort();
        $origin = strtolower($origins[0]);
        $base = 'https://'.$host;

        if ($port === 443) {
            return $origin === $base || $origin === $base.':443';
        }

        return $port >= 1 && $port <= 65535 && $origin === $base.':'.$port;
    }

    /**
     * Accept form/JSON body tokens and Laravel's two supported CSRF headers,
     * but never promote a query-string token to a valid request credential.
     */
    public function tokenFromRequest(Request $request, bool $serialized): ?string
    {
        $body = $request->isJson()
            ? $request->json()->all()
            : $request->request->all();

        if (array_key_exists('_token', $body)) {
            return is_string($body['_token']) ? $body['_token'] : null;
        }

        $tokens = $request->headers->all('x-csrf-token');

        if ($tokens !== []) {
            return count($tokens) === 1 && is_string($tokens[0]) ? $tokens[0] : null;
        }

        $encrypted = $request->headers->all('x-xsrf-token');

        if (count($encrypted) !== 1 || ! is_string($encrypted[0])) {
            return null;
        }

        try {
            $value = $this->encrypter->decrypt($encrypted[0], $serialized);
        } catch (DecryptException) {
            return null;
        }

        // Bind the encrypted token to the XSRF cookie namespace, including
        // valid previous encryption keys during an application key rotation.
        return is_string($value)
            ? CookieValuePrefix::validate('XSRF-TOKEN', $value, $this->encrypter->getAllKeys())
            : null;
    }
}
