<?php

namespace Tests;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Initialize authentication state for simulated web authentication.
     */
    public function actingAs(
        Authenticatable $user,
        $guard = null
    ) {
        $guard ??= config('auth.defaults.guard');

        parent::actingAs($user, $guard);

        if ($guard === 'web' && $user instanceof User) {
            $this->withSession([
                'auth.version' => $user->auth_version,
            ]);
        }

        return $this;
    }

    /**
     * Clear authentication state for simulated guest requests.
     */
    public function actingAsGuest($guard = null)
    {
        $guard ??= config('auth.defaults.guard');

        parent::actingAsGuest($guard);

        if ($guard === 'web') {
            $this->app['session']->forget('auth.version');
        }

        return $this;
    }
}
