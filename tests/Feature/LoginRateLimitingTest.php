<?php

use App\Models\User;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

it('rate limits repeated web login requests', function (): void {
    $this->actingAsGuest();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => 'staff@example.test',
                'password' => 'IncorrectPassword123!',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
    }

    $this->post(route('login.store'), [
        'email' => 'staff@example.test',
        'password' => 'IncorrectPassword123!',
    ])
        ->assertStatus(429)
        ->assertHeader('Retry-After');

    $this->assertGuest('web');
});

it('allows login requests again after the short term rate limit expires', function (): void {
    $this->actingAsGuest();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => 'staff@example.test',
                'password' => 'IncorrectPassword123!',
            ])
            ->assertRedirect(route('login'));
    }

    $this->post(route('login.store'), [
        'email' => 'staff@example.test',
        'password' => 'IncorrectPassword123!',
    ])->assertStatus(429);

    $this->travel(61)->seconds();

    $this->from(route('login'))
        ->post(route('login.store'), [
            'email' => 'staff@example.test',
            'password' => 'IncorrectPassword123!',
        ])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');
});

it('preserves successful authentication within the permitted request limit', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $this->actingAsGuest();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'OriginalPassword123!',
    ])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('auth.version', $user->auth_version);

    $this->assertAuthenticatedAs($user);
});

it('registers a dedicated named web login rate limiter', function (): void {
    expect(
        app(CacheRateLimiter::class)
            ->limiter('login')
    )->not->toBeNull();
});

it('applies the dedicated named rate limiter to the web login route', function (): void {
    $route = app('router')
        ->getRoutes()
        ->getByName('login.store');

    expect($route)->not->toBeNull();

    expect($route->gatherMiddleware())
        ->toContain('throttle:login');
});

it('configures both short term and longer term login rate limits', function (): void {
    $limiter = RateLimiter::limiter('login');

    expect($limiter)->not->toBeNull();

    $request = Request::create(
        '/login',
        'POST',
        ['email' => 'staff@example.test'],
        [],
        [],
        ['REMOTE_ADDR' => '192.0.2.10']
    );

    $limits = $limiter($request);

    expect($limits)->toHaveCount(2);

    expect($limits[0]->maxAttempts)->toBe(5);
    expect($limits[0]->decaySeconds)->toBe(60);

    expect($limits[1]->maxAttempts)->toBe(10);
    expect($limits[1]->decaySeconds)->toBe(600);

    expect($limits[0]->key)
        ->not->toBe($limits[1]->key);
});

it('normalizes email addresses consistently for login rate limiting', function (): void {
    $limiter = RateLimiter::limiter('login');

    $firstRequest = Request::create(
        '/login',
        'POST',
        ['email' => 'staff@example.test'],
        [],
        [],
        ['REMOTE_ADDR' => '192.0.2.10']
    );

    $secondRequest = Request::create(
        '/login',
        'POST',
        ['email' => ' STAFF@EXAMPLE.TEST '],
        [],
        [],
        ['REMOTE_ADDR' => '192.0.2.10']
    );

    $firstLimits = $limiter($firstRequest);
    $secondLimits = $limiter($secondRequest);

    expect($firstLimits[0]->key)
        ->toBe($secondLimits[0]->key);

    expect($firstLimits[1]->key)
        ->toBe($secondLimits[1]->key);
});

it('excludes raw email addresses and passwords from login rate limiter keys', function (): void {
    $limiter = RateLimiter::limiter('login');

    $request = Request::create(
        '/login',
        'POST',
        [
            'email' => 'staff@example.test',
            'password' => 'OriginalPassword123!',
        ],
        [],
        [],
        ['REMOTE_ADDR' => '192.0.2.10']
    );

    foreach ($limiter($request) as $limit) {
        expect($limit->key)
            ->not->toContain('staff@example.test');

        expect($limit->key)
            ->not->toContain('OriginalPassword123!');
    }
});

it('handles malformed email input without rate limiter exceptions', function (): void {
    $this->actingAsGuest();

    $this->from(route('login'))
        ->post(route('login.store'), [
            'email' => ['invalid-email'],
            'password' => 'OriginalPassword123!',
        ])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');

    $this->assertGuest('web');
});

it('preserves required email validation under login rate limiting', function (): void {
    $this->actingAsGuest();

    $this->from(route('login'))
        ->post(route('login.store'), [
            'password' => 'OriginalPassword123!',
        ])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');

    $this->assertGuest('web');
});

it('preserves the existing password change rate limit', function (): void {
    $route = app('router')
        ->getRoutes()
        ->getByName('profile.password.update');

    expect($route)->not->toBeNull();

    expect($route->gatherMiddleware())
        ->toContain('throttle:5,1');
});

it('does not apply login submission throttling to the login page', function (): void {
    $this->actingAsGuest();

    $route = app('router')
        ->getRoutes()
        ->getByName('login');

    expect($route)->not->toBeNull();

    expect($route->gatherMiddleware())
        ->not->toContain('throttle:login');

    $this->get(route('login'))
        ->assertOk();
});

it('enforces the longer term login rate limit across short term windows', function (): void {
    $this->actingAsGuest();

    $credentials = [
        'email' => 'staff@example.test',
        'password' => 'IncorrectPassword123!',
    ];

    try {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('login'))
                ->post(route('login.store'), $credentials)
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors('email');
        }

        $this->travel(61)->seconds();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from(route('login'))
                ->post(route('login.store'), $credentials)
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors('email');
        }

        $this->travel(61)->seconds();

        $this->post(route('login.store'), $credentials)
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->assertGuest('web');

        $this->travel(601)->seconds();

        $this->from(route('login'))
            ->post(route('login.store'), $credentials)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest('web');
    } finally {
        $this->travelBack();
    }
});
