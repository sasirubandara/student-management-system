<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

it('prevents caching of confidential application pages', function (string $routeName): void {
    $user = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $response = $this->actingAs($user)
        ->get(route($routeName));

    $response->assertOk();

    expect($response->headers->hasCacheControlDirective('private'))
        ->toBeTrue();

    expect($response->headers->hasCacheControlDirective('no-store'))
        ->toBeTrue();

    expect($response->headers->hasCacheControlDirective('public'))
        ->toBeFalse();
})->with([
    'dashboard' => ['dashboard'],
    'personal profile' => ['profile.edit'],
    'student directory' => ['students.index'],
    'teacher directory' => ['teachers.index'],
    'academic reports' => ['reports.index'],
    'user management' => ['users.index'],
    'audit logs' => ['audit-logs.index'],
    'application settings' => ['settings.edit'],
]);

it('prevents caching of the login page', function (): void {
    $response = $this->actingAsGuest()
        ->get(route('login'));

    $response->assertOk();

    expect($response->headers->hasCacheControlDirective('private'))
        ->toBeTrue();

    expect($response->headers->hasCacheControlDirective('no-store'))
        ->toBeTrue();
});

it('prevents caching of successful authentication responses', function (): void {
    $user = User::factory()->create([
        'password' => 'OriginalPassword123!',
        'is_active' => true,
    ]);

    $response = $this->actingAsGuest()
        ->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'OriginalPassword123!',
        ]);

    $response->assertRedirect(route('dashboard'));

    expect($response->headers->hasCacheControlDirective('private'))
        ->toBeTrue();

    expect($response->headers->hasCacheControlDirective('no-store'))
        ->toBeTrue();

    $this->assertAuthenticatedAs($user);
});

it('prevents caching of unsuccessful authentication responses', function (): void {
    $response = $this->actingAsGuest()
        ->from(route('login'))
        ->post(route('login.store'), [
            'email' => 'staff@example.test',
            'password' => 'IncorrectPassword123!',
        ]);

    $response
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');

    expect($response->headers->hasCacheControlDirective('no-store'))
        ->toBeTrue();

    $this->assertGuest('web');
});

it('prevents caching of logout responses', function (): void {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->post(route('logout'));

    $response->assertRedirect(route('login'));

    expect($response->headers->hasCacheControlDirective('private'))
        ->toBeTrue();

    expect($response->headers->hasCacheControlDirective('no-store'))
        ->toBeTrue();

    $this->assertGuest('web');
});

it('prevents caching of authentication redirects from protected routes', function (): void {
    $response = $this->actingAsGuest()
        ->get(route('dashboard'));

    $response->assertRedirect(route('login'));

    expect($response->headers->hasCacheControlDirective('no-store'))
        ->toBeTrue();
});

it('prevents caching of forbidden protected application responses', function (): void {
    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $response = $this->actingAs($user)
        ->get(route('users.index'));

    $response->assertForbidden();

    expect($response->headers->hasCacheControlDirective('no-store'))
        ->toBeTrue();
});

it('does not impose sensitive response caching restrictions on public routes', function (string $path): void {
    $response = $this->actingAsGuest()
        ->get($path);

    $response->assertOk();

    expect($response->headers->hasCacheControlDirective('no-store'))
        ->toBeFalse();
})->with([
    'public home page' => ['/'],
    'health endpoint' => ['/up'],
]);

it('preserves existing protected download caching and content headers', function (): void {
    Route::middleware(['web', 'auth'])
        ->get('/sensitive-cache-test-download', function () {
            return response()->streamDownload(
                function (): void {
                    echo 'student_number,name';
                },
                'test.csv',
                [
                    'Content-Type' => 'text/csv',
                    'Cache-Control' => 'no-store, no-cache, must-revalidate',
                ]
            );
        });

    $response = $this->get('/sensitive-cache-test-download');

    $response
        ->assertOk()
        ->assertDownload('test.csv');

    expect($response->headers->get('Content-Type'))
        ->toStartWith('text/csv');

    foreach (['private', 'no-store', 'no-cache', 'must-revalidate'] as $directive) {
        expect($response->headers->hasCacheControlDirective($directive))
            ->toBeTrue();
    }
});

it('replaces public caching directives on protected responses', function (): void {
    Route::middleware(['web', 'auth'])
        ->get('/sensitive-cache-test-public-policy', function () {
            return response()->json([
                'status' => 'success',
            ], 200, [
                'Cache-Control' => 'public, max-age=300, s-maxage=600',
            ]);
        });

    $response = $this->get('/sensitive-cache-test-public-policy');

    $response
        ->assertOk()
        ->assertExactJson([
            'status' => 'success',
        ]);

    expect($response->headers->hasCacheControlDirective('private'))
        ->toBeTrue();

    expect($response->headers->hasCacheControlDirective('no-store'))
        ->toBeTrue();

    expect($response->headers->hasCacheControlDirective('public'))
        ->toBeFalse();

    expect($response->headers->hasCacheControlDirective('s-maxage'))
        ->toBeFalse();
});

it('preserves explicitly configured caching on unrelated public responses', function (): void {
    Route::get('/sensitive-cache-test-public-response', function () {
        return response('Public content', 200, [
            'Cache-Control' => 'public, max-age=300',
        ]);
    });

    $response = $this->actingAsGuest()
        ->get('/sensitive-cache-test-public-response');

    $response
        ->assertOk()
        ->assertSee('Public content');

    expect($response->headers->hasCacheControlDirective('public'))
        ->toBeTrue();

    expect($response->headers->getCacheControlDirective('max-age'))
        ->toEqual(300);

    expect($response->headers->hasCacheControlDirective('no-store'))
        ->toBeFalse();
});
