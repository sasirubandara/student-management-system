<?php

namespace App\Http\Middleware;

use App\Services\ProductionCsrfPolicy;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Exceptions\OriginMismatchException;

class EnforceProductionCsrf extends PreventRequestForgery
{
    public function __construct(
        Application $app,
        Encrypter $encrypter,
        private readonly ProductionCsrfPolicy $policy,
    ) {
        parent::__construct($app, $encrypter);
    }

    protected function inExceptArray($request)
    {
        // All production web mutation routes require request-forgery protection.
        return ! $this->policy->isProduction() && parent::inExceptArray($request);
    }

    protected function hasValidOrigin($request)
    {
        if (! $this->policy->isProduction()) {
            return parent::hasValidOrigin($request);
        }

        if (! $this->policy->allowsMutationOrigin($request)) {
            throw new OriginMismatchException('Origin mismatch.');
        }

        // Continue to Laravel's timing-safe session token comparison even
        // when the browser supplies valid same-origin metadata.
        return false;
    }

    protected function getTokenFromRequest($request)
    {
        return $this->policy->isProduction()
            ? $this->policy->tokenFromRequest($request, static::serialized())
            : parent::getTokenFromRequest($request);
    }
}
