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
     * Browser metadata is supplementary evidence, never a substitute for a token.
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

        $allowed = $this->requestOrigins($request);

        if ($allowed === []) {
            return false;
        }

        $origins = $request->headers->all('origin');

        if ($origins !== []) {
            $origin = $this->singleValue($origins);

            if ($origin === null || ! in_array(strtolower($origin), $allowed, true)) {
                return false;
            }
        }

        // A Referer may contain a path and query. Validate its exact authority
        // as additional evidence, including when the Origin header is absent.
        $referers = $request->headers->all('referer');

        if ($referers === []) {
            return true;
        }

        $referer = $this->singleValue($referers);

        return $referer !== null
            && ! str_contains($referer, '\\')
            && preg_match('#\A(https://[^/?\x00-\x20\x7f\#]+)(?:[/?][^\x00-\x20\x7f\#]*)?\z#i', $referer, $parts) === 1
            && in_array(strtolower($parts[1]), $allowed, true);
    }

    /**
     * @return list<string>
     */
    private function requestOrigins(Request $request): array
    {
        // Do not substitute the canonical APP_URL for an approved alias.
        $base = 'https://'.strtolower($request->getHost());
        $port = (int) $request->getPort();

        if ($port === 443) {
            return [$base, $base.':443'];
        }

        return $port >= 1 && $port <= 65535 ? [$base.':'.$port] : [];
    }

    /**
     * Accept body tokens and Laravel's two supported CSRF headers. Reject
     * query-string credentials and ambiguous or conflicting supplied tokens.
     */
    public function tokenFromRequest(Request $request, bool $serialized): ?string
    {
        if (array_key_exists('_token', $request->query->all())) {
            return null;
        }

        $body = $request->isJson()
            ? $request->json()->all()
            : $request->request->all();

        $candidates = [];

        if (array_key_exists('_token', $body)) {
            $candidates[] = $this->nonEmptyString($body['_token']);
        }

        $tokens = $request->headers->all('x-csrf-token');

        if ($tokens !== []) {
            $candidates[] = $this->singleValue($tokens);
        }

        $encrypted = $request->headers->all('x-xsrf-token');

        if ($encrypted !== []) {
            $candidates[] = $this->decryptXsrfToken($this->singleValue($encrypted), $serialized);
        }

        $token = $candidates[0] ?? null;

        if ($token === null) {
            return null;
        }

        foreach ($candidates as $candidate) {
            if ($candidate === null || ! hash_equals($token, $candidate)) {
                return null;
            }
        }

        return $token;
    }

    private function singleValue(array $values): ?string
    {
        return count($values) === 1 ? $this->nonEmptyString($values[0]) : null;
    }

    private function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function decryptXsrfToken(?string $encrypted, bool $serialized): ?string
    {
        if ($encrypted === null) {
            return null;
        }

        try {
            $value = $this->encrypter->decrypt($encrypted, $serialized);
        } catch (DecryptException) {
            return null;
        }

        // Bind the encrypted token to the XSRF cookie namespace, including
        // valid previous encryption keys during an application key rotation.
        return is_string($value)
            ? $this->nonEmptyString(CookieValuePrefix::validate('XSRF-TOKEN', $value, $this->encrypter->getAllKeys()))
            : null;
    }
}
