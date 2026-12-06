<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasSupportedRole
{
    /**
     * Restrict application access to supported account roles.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless(
            $user instanceof User
            && ($user->isAdmin() || $user->isStaff()),
            403
        );

        return $next($request);
    }
}
