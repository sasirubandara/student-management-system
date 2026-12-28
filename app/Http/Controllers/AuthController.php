<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ProductionUrlPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthController extends Controller
{
    /**
     * Display the login page.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Authenticate the user.
     */
    public function store(
        Request $request,
        AuditLogger $auditLogger,
        ProductionUrlPolicy $urls,
    ): RedirectResponse {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (Auth::attempt(
            array_merge($credentials, [
                'is_active' => true,
                'role' => [
                    User::ROLE_ADMIN,
                    User::ROLE_STAFF,
                ],
            ]),
            $request->boolean('remember')
        )) {
            // Regenerate the session to prevent session fixation.
            $request->session()->regenerate();

            $auditLogger->recordWebLogin($request->user());

            if ($urls->isProduction()) {
                $intended = $urls->secureIntendedDestination($request->session()->pull('url.intended'));

                return redirect()->to($intended ?? route('dashboard'));
            }

            return redirect()->intended(
                route('dashboard')
            );
        }

        $auditLogger->recordFailedWebLogin($request->ip());

        return back()
            ->withErrors([
                'email' => 'The provided credentials do not match our records.',
            ])
            ->onlyInput('email');
    }

    /**
     * Log out the authenticated user.
     */
    public function destroy(
        Request $request,
        AuditLogger $auditLogger
    ): RedirectResponse {
        $actor = $request->user();

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $auditLogger->recordWebLogout($actor);

        return redirect()
            ->route('login')
            ->with('status', 'You have been logged out successfully.');
    }
}
