<?php

namespace App\Services;

use Closure;
use DateTimeImmutable;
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

        if ($status >= 400 && $status < 600) {
            $response = $exception instanceof ValidationException && $exception->response === null
                && $status === 422 && $this->expectsJson($request)
                ? new JsonResponse([
                    'message' => $exception->getMessage(),
                    'errors' => $exception->errors(),
                ], $status, $this->protocolHeaders($status, $response->headers->all()))
                : $this->error($request, $status, $response->headers->all());

            if ($request->isMethod('HEAD')) {
                $response->setContent('');
            }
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

    public function expectsJson(Request $request): bool
    {
        return $request->is('api', 'api/*') || $request->expectsJson();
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
        $headers = $this->protocolHeaders($status, $headers);
        $headers['Cache-Control'] = 'private, no-store';

        if ($this->expectsJson($request)) {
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

    /**
     * Preserve only relevant protocol headers with predictable value shapes.
     * Authentication challenge parameters remain intentional application data.
     */
    private function protocolHeaders(int $status, array $headers): array
    {
        $safe = [];

        foreach (array_change_key_case($headers) as $name => $values) {
            $values = is_array($values) ? $values : [$values];

            if ($values === [] || (count($values) !== 1 && ! in_array($name, ['allow', 'www-authenticate', 'proxy-authenticate', 'upgrade'], true))) {
                continue;
            }

            $validated = [];

            foreach ($values as $value) {
                $value = is_int($value) ? (string) $value : $value;

                if (! is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value) !== 0 || ! $this->validProtocolValue($status, $name, $value)) {
                    continue 2;
                }

                $validated[] = $value;
            }

            $safe[$name] = $validated;
        }

        return $safe;
    }

    private function validProtocolValue(int $status, string $name, string $value): bool
    {
        return match ($name) {
            'allow' => $status === 405 && preg_match('/\A(?:GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS|CONNECT|TRACE)(?: *, *(?:GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS|CONNECT|TRACE))*\z/', $value) === 1,
            'retry-after' => in_array($status, [413, 429, 503], true) && $this->validRetryAfter($value),
            'www-authenticate' => $status === 401 && $this->validChallenge($value),
            'proxy-authenticate' => $status === 407 && $this->validChallenge($value),
            'content-range' => $status === 416 && preg_match('~\Abytes (?:[0-9]+-[0-9]+/(?:[0-9]+|\*)|\*/[0-9]+)\z~', $value) === 1,
            'upgrade' => $status === 426 && preg_match('~\A(?:websocket|h2c|h2|HTTP/[123](?:\.[01])?)(?: *, *(?:websocket|h2c|h2|HTTP/[123](?:\.[01])?))*\z~i', $value) === 1,
            'x-ratelimit-limit', 'x-ratelimit-remaining', 'x-ratelimit-reset',
            'ratelimit-limit', 'ratelimit-remaining', 'ratelimit-reset' => preg_match('/\A[0-9]{1,20}\z/', $value) === 1,
            default => false,
        };
    }

    private function validRetryAfter(string $value): bool
    {
        if (preg_match('/\A[0-9]{1,20}\z/', $value) === 1) {
            return true;
        }

        $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $value);

        return $date !== false && $date->format(DATE_RFC7231) === $value;
    }

    private function validChallenge(string $value): bool
    {
        return preg_match('/\A(?:Basic|Bearer|Digest|Negotiate)(?: +[^\x00-\x1f\x7f]+)?\z/i', $value) === 1;
    }
}
