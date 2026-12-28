<?php

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    config([
        'app.env' => 'production',
        'app.url' => 'https://exception-verification.example.test',
        'app.debug' => false,
        'security.transport.trusted_hosts' => [],
        'security.transport.trusted_proxies' => [],
        'security.headers.hsts.enabled' => true,
        'security.headers.hsts.max_age' => 31536000,
        'security.headers.hsts.include_subdomains' => false,
    ]);
});

function productionExceptionUrl(string $path): string
{
    return 'https://exception-verification.example.test'.$path;
}

function expectConfidentialException(TestResponse $response, int $status, string ...$markers): void
{
    $response->assertStatus($status)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');

    foreach ($markers as $marker) {
        $response->assertDontSee($marker, false);
    }
}

function expectPrivateExceptionCache(TestResponse $response): void
{
    expect($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('public'))->toBeFalse()
        ->and($response->headers->hasCacheControlDirective('s-maxage'))->toBeFalse();
}

it('suppresses exception details in production JSON even if debug is mistakenly enabled', function (string $type, bool $debug): void {
    config(['app.debug' => $debug]);

    Route::get('/api/v1/exception-probe', function () use ($type): never {
        throw match ($type) {
            'database' => new QueryException('private-connection-marker', 'select * from private_table_marker where email = ?', ['private-binding-marker'], new PDOException('private-driver-marker')),
            'nested' => new RuntimeException('private-exception-marker', 0, new RuntimeException('private-previous-marker')),
            default => new RuntimeException('private-exception-marker'),
        };
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe?token=private-query-marker'));

    expectConfidentialException($response, 500, 'private-exception-marker', 'private-previous-marker', 'private-table-marker', 'private_table_marker', 'private-connection-marker', 'private-binding-marker', 'private-driver-marker', 'private-query-marker');

    expect(array_keys($response->json()))->toBe(['message']);
    expectPrivateExceptionCache($response);
})->with(['runtime', 'nested', 'database'])->with([true, false]);

it('renders a confidential HTML server error rather than a debug exception page in production', function (bool $debug): void {
    config(['app.debug' => $debug]);

    Route::get('/exception-probe', function (): never {
        throw new RuntimeException('private-html-exception-marker', 0, new RuntimeException('private-html-previous-marker'));
    });

    $response = $this->get(productionExceptionUrl('/exception-probe?credential=private-html-query-marker'));

    expectConfidentialException($response, 500, 'private-html-exception-marker', 'private-html-previous-marker', 'private-html-query-marker');
    expect($response->headers->get('Content-Type'))->toStartWith('text/html');
})->with([true, false]);

it('does not expose arbitrary HTTP exception messages in production JSON', function (int $status): void {
    Route::get('/api/v1/exception-probe', function () use ($status): never {
        throw new HttpException($status, 'private-http-exception-marker');
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));

    expectConfidentialException($response, $status, 'private-http-exception-marker');
    expect(array_keys($response->json()))->toBe(['message']);
    expectPrivateExceptionCache($response);
})->with([400, 403, 404, 409, 500, 503]);

it('does not expose arbitrary HTTP exception messages in production HTML', function (int $status): void {
    Route::get('/exception-probe', function () use ($status): never {
        throw new HttpException($status, 'private-html-http-marker');
    });

    $response = $this->get(productionExceptionUrl('/exception-probe'));

    expectConfidentialException($response, $status, 'private-html-http-marker');
    expect($response->headers->get('Content-Type'))->toStartWith('text/html');
})->with([403, 404, 503]);

it('keeps JSON routing errors confidential even when a sensitive string occurs in the unmatched route', function (): void {
    $response = $this->get(productionExceptionUrl('/api/v1/private-unmatched-route-marker'));

    expectConfidentialException($response, 404, 'private-unmatched-route-marker');
    expect($response->headers->get('Content-Type'))->toStartWith('application/json');
    expect(array_keys($response->json()))->toBe(['message']);
    expectPrivateExceptionCache($response);
});

it('sanitizes prebuilt server exception responses and removes unsafe cache directives', function (): void {
    Route::get('/api/v1/exception-probe', function (): never {
        throw new HttpResponseException(response()->json([
            'message' => 'private-prebuilt-exception-marker',
            'trace' => ['private-prebuilt-trace-marker'],
        ], 503, [
            'Cache-Control' => 'public, max-age=3600, s-maxage=3600',
            'Retry-After' => '120',
        ]));
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));

    expectConfidentialException($response, 503, 'private-prebuilt-exception-marker', 'private-prebuilt-trace-marker');
    $response->assertHeader('Retry-After', '120');
    expect(array_keys($response->json()))->toBe(['message']);
    expectPrivateExceptionCache($response);
});

it('prevents caching of production routing and server exceptions outside API v1', function (string $type): void {
    Route::get('/exception-probe', function (): never {
        throw new RuntimeException('private-cache-exception-marker');
    });
    Route::get('/exception-method-probe', fn () => response()->noContent());

    $response = match ($type) {
        'missing' => $this->get(productionExceptionUrl('/missing-exception-probe'))->assertNotFound(),
        'method' => $this->post(productionExceptionUrl('/exception-method-probe'))->assertStatus(405),
        default => $this->get(productionExceptionUrl('/exception-probe'))->assertStatus(500),
    };

    expectPrivateExceptionCache($response);
})->with(['missing', 'method', 'server']);

it('retains protocol headers while suppressing arbitrary rate limit exception details', function (): void {
    Route::get('/api/v1/exception-probe', function (): never {
        throw new HttpException(429, 'private-throttle-exception-marker', null, ['Retry-After' => '60']);
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));

    expectConfidentialException($response, 429, 'private-throttle-exception-marker');
    $response->assertHeader('Retry-After', '60');
    expectPrivateExceptionCache($response);
});

it('preserves the method allow header for production method errors', function (): void {
    Route::get('/api/v1/exception-method-probe', fn () => response()->noContent());

    $response = $this->postJson(productionExceptionUrl('/api/v1/exception-method-probe'))
        ->assertStatus(405);

    expect($response->headers->get('Allow'))->toContain('GET', 'HEAD');
    expectPrivateExceptionCache($response);
});

it('preserves JSON field validation errors and their status in production', function (): void {
    Route::post('/api/v1/exception-validation-probe', function (Request $request) {
        return $request->validate(['email' => ['required', 'email']]);
    });

    $response = $this->postJson(productionExceptionUrl('/api/v1/exception-validation-probe'), [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email'])
        ->assertJsonStructure(['message', 'errors' => ['email']]);

    expectPrivateExceptionCache($response);
});

it('preserves normal unauthenticated API response contracts in production', function (): void {
    $response = $this->actingAsGuest()
        ->getJson(productionExceptionUrl('/api/v1/students'))
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);

    expectPrivateExceptionCache($response);
});

it('does not advertise HSTS on rejected production authorities', function (): void {
    $response = $this->getJson('https://untrusted-exception.example.test/api/v1/students')
        ->assertBadRequest()
        ->assertHeaderMissing('Strict-Transport-Security')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expectPrivateExceptionCache($response);
});

it('preserves diagnostic JSON rendering in a nonproduction debug environment', function (): void {
    config(['app.env' => 'local', 'app.debug' => true]);

    Route::get('/api/v1/exception-probe', function (): never {
        throw new RuntimeException('synthetic-development-diagnostic-marker');
    });

    $this->getJson(productionExceptionUrl('/api/v1/exception-probe'))
        ->assertStatus(500)
        ->assertJsonPath('message', 'synthetic-development-diagnostic-marker')
        ->assertJsonStructure(['message', 'exception', 'file', 'line', 'trace']);
});

it('does not change successful public response bodies or caching contracts', function (): void {
    Route::get('/exception-success-probe', fn () => response('public synthetic content', 200, ['Cache-Control' => 'public, max-age=60']));

    $response = $this->get(productionExceptionUrl('/exception-success-probe'))
        ->assertOk()
        ->assertSee('public synthetic content');

    expect($response->headers->hasCacheControlDirective('public'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeFalse();
});

it('discards unrelated exception response headers but preserves recognized protocol headers', function (): void {
    Route::get('/api/v1/exception-probe', function (): never {
        throw new HttpResponseException(response()->json(['message' => 'private-response-marker'], 503, [
            'Retry-After' => '90',
            'X-Private-Debug' => 'private-header-marker',
            'ETag' => '"private-etag-marker"',
            'Content-Disposition' => 'attachment; filename=private-filename-marker.pdf',
            'Location' => 'https://exception-verification.example.test/private-location-marker',
        ]));
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));

    expectConfidentialException($response, 503, 'private-response-marker');
    $response->assertHeader('Retry-After', '90')
        ->assertHeaderMissing('X-Private-Debug')
        ->assertHeaderMissing('ETag')
        ->assertHeaderMissing('Content-Disposition')
        ->assertHeaderMissing('Location');
    expectPrivateExceptionCache($response);
});

it('retains the challenge header rather than the exception message on authentication protocol errors', function (): void {
    Route::get('/api/v1/exception-probe', function (): never {
        throw new HttpException(401, 'private-challenge-marker', null, ['WWW-Authenticate' => 'Bearer realm="application"']);
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));

    expectConfidentialException($response, 401, 'private-challenge-marker');
    $response->assertHeader('WWW-Authenticate', 'Bearer realm="application"');
    expectPrivateExceptionCache($response);
});

it('does not mutate the configured debug setting while producing a confidential exception response', function (): void {
    config(['app.debug' => true]);

    Route::get('/api/v1/exception-probe', function (): never {
        throw new RuntimeException('private-lifecycle-marker');
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));
    expectConfidentialException($response, 500, 'private-lifecycle-marker');
    expect(config('app.debug'))->toBeTrue();

    config(['app.env' => 'local']);

    $this->getJson(productionExceptionUrl('/api/v1/exception-probe'))
        ->assertStatus(500)
        ->assertJsonPath('message', 'private-lifecycle-marker');
});

class ProductionExceptionProbeController
{
    public function __invoke(): never
    {
        throw new HttpResponseException(response()->json(['message' => 'private-controller-exception-marker'], 503));
    }
}

it('sanitizes prebuilt exception responses returned by controller actions', function (): void {
    Route::get('/api/v1/exception-controller-probe', ProductionExceptionProbeController::class);

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-controller-probe'));

    expectConfidentialException($response, 503, 'private-controller-exception-marker');
    expectPrivateExceptionCache($response);
});

it('sanitizes prebuilt client error exceptions without changing ordinary client error responses', function (): void {
    Route::get('/api/v1/exception-client-probe', function (): never {
        throw new HttpResponseException(response()->json(['message' => 'private-client-exception-marker'], 403));
    });
    Route::get('/api/v1/ordinary-client-probe', fn () => response()->json(['message' => 'Explicit application response.'], 403));

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-client-probe'));
    expectConfidentialException($response, 403, 'private-client-exception-marker');
    expectPrivateExceptionCache($response);

    $this->getJson(productionExceptionUrl('/api/v1/ordinary-client-probe'))
        ->assertForbidden()
        ->assertExactJson(['message' => 'Explicit application response.']);
});

it('preserves native prebuilt exception responses outside production', function (): void {
    config(['app.env' => 'local']);

    Route::get('/api/v1/exception-probe', function (): never {
        throw new HttpResponseException(response()->json(['message' => 'development-response-marker'], 503));
    });

    $this->getJson(productionExceptionUrl('/api/v1/exception-probe'))
        ->assertStatus(503)
        ->assertExactJson(['message' => 'development-response-marker']);
});

class ProductionRenderableExceptionProbe extends RuntimeException
{
    public function render(Request $request): Response
    {
        return response()->json(['message' => 'private-renderer-marker'], 503, ['X-Private-Debug' => 'private-renderer-header-marker']);
    }
}

class ProductionResponsableExceptionProbe extends RuntimeException implements Responsable
{
    public function toResponse($request)
    {
        return response()->json(['message' => 'private-responsable-marker'], 503);
    }
}

class ProductionValidationRendererProbe extends ValidationException
{
    public function render(Request $request): Response
    {
        return response()->json(['message' => 'private-validation-renderer-marker', 'trace' => ['private-validation-trace-marker']], 422, ['X-Private-Debug' => 'private-validation-header-marker']);
    }
}

it('sanitizes independently rendered and responsable exceptions', function (string $type): void {
    Route::get('/api/v1/exception-probe', function () use ($type): never {
        throw $type === 'render' ? new ProductionRenderableExceptionProbe : new ProductionResponsableExceptionProbe;
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));

    expectConfidentialException($response, 503, 'private-renderer-marker', 'private-responsable-marker');
    $response->assertHeaderMissing('X-Private-Debug');
    expect(array_keys($response->json()))->toBe(['message']);
    expectPrivateExceptionCache($response);
})->with(['render', 'responsable']);

it('rebuilds a custom validation renderer from the actual validator contract', function (): void {
    Route::get('/api/v1/exception-probe', function (): never {
        throw new ProductionValidationRendererProbe(Validator::make([], ['email' => ['required', 'email']]));
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));

    expectConfidentialException($response, 422, 'private-validation-renderer-marker', 'private-validation-trace-marker');
    $response->assertJsonValidationErrors(['email'])
        ->assertHeaderMissing('X-Private-Debug');
    expect(array_keys($response->json()))->toBe(['message', 'errors']);
    expectPrivateExceptionCache($response);
});

it('does not invoke a streamed exception response callback while sanitizing the response', function (): void {
    $executed = false;

    Route::get('/api/v1/exception-probe', function () use (&$executed): never {
        throw new HttpResponseException(new StreamedResponse(function () use (&$executed): void {
            $executed = true;
            echo 'private-stream-marker';
        }, 503, ['Content-Type' => 'text/plain']));
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));

    expectConfidentialException($response, 503, 'private-stream-marker');
    expect($executed)->toBeFalse()
        ->and($response->json())->toBe(['message' => 'Service Unavailable']);
    expectPrivateExceptionCache($response);
});

it('removes malformed or irrelevant values from protocol response headers', function (int $status, string $header, string $value): void {
    Route::get('/api/v1/exception-probe', function () use ($status, $header, $value): never {
        throw new HttpException($status, 'private-protocol-exception-marker', null, [$header => $value]);
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));

    expectConfidentialException($response, $status, 'private-protocol-exception-marker');
    $response->assertHeaderMissing($header);
    expectPrivateExceptionCache($response);
})->with([
    'retry after' => [503, 'Retry-After', 'private-retry-marker'],
    'irrelevant retry after' => [500, 'Retry-After', '60'],
    'rate limit' => [429, 'X-RateLimit-Remaining', 'private-quota-marker'],
    'invalid allow' => [405, 'Allow', 'GET, private-method-marker'],
    'invalid range' => [416, 'Content-Range', 'private-range-marker'],
    'irrelevant challenge' => [500, 'WWW-Authenticate', 'Bearer realm="application"'],
    'invalid challenge' => [401, 'WWW-Authenticate', 'private-challenge-marker'],
    'invalid upgrade' => [426, 'Upgrade', 'private-upgrade-marker'],
]);

it('preserves well-formed protocol response headers', function (int $status, string $header, string $value): void {
    Route::get('/api/v1/exception-probe', function () use ($status, $header, $value): never {
        throw new HttpException($status, 'private-protocol-marker', null, [$header => $value]);
    });

    $response = $this->getJson(productionExceptionUrl('/api/v1/exception-probe'));

    expectConfidentialException($response, $status, 'private-protocol-marker');
    $response->assertHeader($header, $value);
    expectPrivateExceptionCache($response);
})->with([
    'retry date' => [503, 'Retry-After', 'Wed, 01 Jan 2031 00:00:00 GMT'],
    'quota' => [429, 'X-RateLimit-Remaining', '0'],
    'range' => [416, 'Content-Range', 'bytes */1000'],
    'upgrade' => [426, 'Upgrade', 'websocket'],
]);

it('returns no exception body for matched and unmatched HEAD requests', function (bool $matched): void {
    Route::get('/exception-probe', function (): never {
        throw new RuntimeException('private-head-marker');
    });

    $response = $this->head(productionExceptionUrl($matched ? '/exception-probe' : '/missing-exception-probe'));

    expectConfidentialException($response, $matched ? 500 : 404, 'private-head-marker');
    expect($response->getContent())->toBe('');
    expectPrivateExceptionCache($response);
})->with([true, false]);

it('uses a JSON exception representation at the API root even without an accept header', function (): void {
    $response = $this->get(productionExceptionUrl('/api'));

    expectConfidentialException($response, 404);
    $response->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message']);
    expectPrivateExceptionCache($response);
});

it('uses a JSON exception representation for non-API requests that explicitly accept JSON', function (): void {
    Route::get('/exception-probe', function (): never {
        throw new RuntimeException('private-json-negotiation-marker');
    });

    $response = $this->getJson(productionExceptionUrl('/exception-probe'));

    expectConfidentialException($response, 500, 'private-json-negotiation-marker');
    $response->assertExactJson(['message' => 'Server Error']);
    expectPrivateExceptionCache($response);
});
