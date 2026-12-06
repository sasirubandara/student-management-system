<?php

it('uses http only session cookies by default', function (): void {
    expect(config('session.http_only'))
        ->toBeTrue();
});

it('uses a restrictive same site session cookie policy by default', function (): void {
    expect(config('session.same_site'))
        ->toBeIn(['lax', 'strict']);
});

it('uses json serialization for session storage', function (): void {
    expect(config('session.serialization'))
        ->toBe('json');
});

it('issues http only session cookies on the login page', function (): void {
    config(['session.http_only' => true]);

    $response = $this->actingAsGuest()
        ->get(route('login'));

    $response->assertOk();

    $cookie = $response->getCookie(
        config('session.cookie'),
        false
    );

    expect($cookie)->not->toBeNull();

    expect($cookie->isHttpOnly())
        ->toBeTrue();
});

it('supports secure session cookies over https', function (): void {
    config([
        'session.secure' => true,
        'session.http_only' => true,
    ]);

    $response = $this->actingAsGuest()
        ->get('https://localhost/login');

    $response->assertOk();

    $cookie = $response->getCookie(
        config('session.cookie'),
        false
    );

    expect($cookie)->not->toBeNull();

    expect($cookie->isSecure())
        ->toBeTrue();

    expect($cookie->isHttpOnly())
        ->toBeTrue();
});

it('applies the configured same site policy to session cookies', function (string $policy): void {
    config(['session.same_site' => $policy]);

    $response = $this->actingAsGuest()
        ->get(route('login'));

    $response->assertOk();

    $cookie = $response->getCookie(
        config('session.cookie'),
        false
    );

    expect($cookie)->not->toBeNull();

    expect($cookie->getSameSite())
        ->toBe($policy);
})->with([
    'lax policy' => ['lax'],
    'strict policy' => ['strict'],
]);
