<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;

class BindAuthenticationVersion
{
    /**
     * Bind the account's authentication version to a newly
     * authenticated web session.
     */
    public function handle(Login $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }

        if (! $event->user instanceof User) {
            return;
        }

        Auth::guard('web')->getSession()->put(
            'auth.version',
            $event->user->auth_version
        );
    }
}
