<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('keeps web login and API token quotas independent', function (bool $limitApi, int $windows) {
    $this->freezeSecond();
    $this->actingAsGuest('web');
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.80']);

    $user = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
        'password' => Hash::make('TestPassword123!'),
    ]);

    $valid = ['email' => $user->email, 'password' => 'TestPassword123!'];
    $invalid = ['email' => $user->email, 'password' => 'IncorrectPassword123!'];
    $api = '/api/v1/auth/token';
    $web = route('login.store');

    for ($window = 0; $window < $windows; $window++) {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if ($limitApi) {
                $this->postJson($api, $invalid)
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors(['email']);
            } else {
                $this->from(route('login'))->post($web, $invalid)
                    ->assertRedirect(route('login'))
                    ->assertSessionHasErrors(['email']);
            }
        }

        if ($windows === 2) {
            $this->travel(61)->seconds();
        }
    }

    $blocked = $limitApi
        ? $this->postJson($api, $valid)
        : $this->post($web, $valid);

    $blocked->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', $windows === 1 ? '5' : '10');

    $this->assertGuest('web');
    expect($user->tokens()->count())->toBe(0);

    if ($limitApi) {
        $this->post($web, $valid)->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user, 'web');
        expect($user->tokens()->count())->toBe(0);
    } else {
        $this->postJson($api, $valid)->assertCreated();
        $this->assertGuest('web');
        expect($user->tokens()->count())->toBe(1);
    }
})->with([
    'API IP limit preserves web access' => [true, 1],
    'web IP limit preserves API access' => [false, 1],
    'API account and IP limit preserves web access' => [true, 2],
    'web account and IP limit preserves API access' => [false, 2],
]);
