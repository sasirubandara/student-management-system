<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class SessionLifecycleService
{
    /**
     * Advance the account's authentication state, rotate its
     * remember token and revoke all personal access tokens.
     *
     * The caller must hold the user record lock within
     * the surrounding security lifecycle transaction.
     *
     * @return int Number of personal access token rows deleted.
     */
    public function advanceAuthenticationVersion(User $user): int
    {
        $user->forceFill([
            'auth_version' => $user->auth_version + 1,
        ]);

        $this->rotateRememberToken($user);

        return $this->revokeApiTokens($user);
    }

    /**
     * Rotate the user's persistent authentication credential.
     */
    public function rotateRememberToken(User $user): void
    {
        $user->setRememberToken(
            Str::random(60)
        );

        if (! $user->save()) {
            throw new RuntimeException('Account security update was cancelled.');
        }
    }

    /**
     * Revoke all personal access tokens belonging to the user.
     */
    public function revokeApiTokens(User $user): int
    {
        return $user->tokens()->delete();
    }

    /**
     * Revoke database-backed sessions belonging to the user.
     *
     * An optional session identifier may be preserved when
     * the current authenticated session must remain active.
     */
    public function revokeDatabaseSessions(
        User $user,
        ?string $exceptSessionId = null
    ): int {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        $query = DB::connection(
            config('session.connection')
        )->table(
            config('session.table', 'sessions')
        )->where(
            'user_id',
            $user->getKey()
        );

        if ($exceptSessionId !== null) {
            $query->where('id', '!=', $exceptSessionId);
        }

        return $query->delete();
    }
}
