<?php

namespace App\Services;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ProductionExceptionResponse
{
    private const PROTOCOL_HEADERS = [
        'allow',
        'retry-after',
        'www-authenticate',
        'proxy-authenticate',
        'content-range',
        'upgrade',
        'x-ratelimit-limit',
        'x-ratelimit-remaining',
        'x-ratelimit-reset',
        'ratelimit-limit',
        'ratelimit-remaining',
        'ratelimit-reset',
    ];

    public function __construct(private readonly Repository $config) {}

    /**
     * Avoid invoking the framework's debug renderer for ordinary production
     * exceptions, even if the cached debug setting is accidentally enabled.
     */
    public function render(Throwable $exception, Request $request): ?Response
    {
        if (! $this->isProduction()
            || $exception instanceof ValidationException
            || $exception instanceof AuthenticationException
            || $exception instanceof HttpResponseException) {
            return null;
        }

        if ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();

            return $status >= 400 && $status < 600
                ? $this->error($request, $status, $exception->getHeaders())
                : null;
        }

        return $this->error($request, 500);
    }

    /**
     * Also cover exceptions which provide their own rendered response or
     * bypass the render callbacks. Retain framework validation contracts and
     * ordinary authentication/validation redirects.
     */
    public function finalize(Response $response, Throwable $exception, Request $request): Response
    {
        if (! $this->isProduction()) {
            return $response;
        }

        $status = $response->getStatusCode();

        if ($status >= 400 && $status < 600
            && ! ($exception instanceof ValidationException && $exception->response === null && $status === 422)) {
            $response = $this->error($request, $status, $response->headers->all());
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Laravel's route action runner returns HttpResponseException responses
     * directly, without invoking the exception handler. Guard this path at
     * the dispatcher boundary while retaining native dispatch behavior.
     */
    public function protectRouteAction(Closure $action, Request $request): mixed
    {
        try {
            return $action();
        } catch (HttpResponseException $exception) {
            if (! $this->isProduction()) {
                throw $exception;
            }

            return $this->finalize($exception->getResponse(), $exception, $request);
        }
    }

    private function isProduction(): bool
    {
        return $this->config->get('app.env') === 'production';
    }

    private function error(Request $request, int $status, array $headers = []): Response
    {
        $message = match ($status) {
            401 => 'Unauthenticated.',
            419 => 'Page Expired.',
            500 => 'Server Error',
            default => Response::$statusTexts[$status] ?? ($status >= 500 ? 'Server Error' : 'Request Failed'),
        };

        // Rebuild instead of mutating a potentially streamed or pre-rendered
        // response. Discard debug, representation and cache metadata; preserve
        // only explicitly recognized protocol and quota headers.
        $headers = array_intersect_key(array_change_key_case($headers), array_flip(self::PROTOCOL_HEADERS));
        $headers['Cache-Control'] = 'private, no-store';

        if ($request->is('api/*') || $request->expectsJson()) {
            return new JsonResponse(['message' => $message], $status, $headers);
        }

        // No templates, session, database, request values or exception data
        // are needed to render an availability or access error.
        $headers['Content-Type'] = 'text/html; charset=UTF-8';
        $title = htmlspecialchars($status.' '.$message, ENT_QUOTES, 'UTF-8');

        return new Response(
            '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.$title.'</title></head><body><main><h1>'.$title.'</h1></main></body></html>',
            $status,
            $headers,
        );
    }
}
