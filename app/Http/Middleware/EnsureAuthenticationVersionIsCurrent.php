<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAuthenticationVersionIsCurrent
{
    /**
     * Require the authenticated web session to match
     * the account's current authentication version.
     */
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $user = $request->user('web');

        if (! $user instanceof User) {
            return $next($request);
        }

        $sessionVersion = $request->session()->get(
            'auth.version'
        );

        if (
            ! is_int($sessionVersion)
            || $sessionVersion !== $user->auth_version
        ) {
            Auth::guard('web')->logoutCurrentDevice();

            $request->session()->invalidate();

            $request->session()->regenerateToken();

            return redirect()
                ->route('login')
                ->with(
                    'status',
                    'Your session is no longer valid. Please log in again.'
                );
        }

        return $next($request);
    }
}
