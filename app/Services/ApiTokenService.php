<?php

namespace App\Services;

use App\Exceptions\ApiCredentialsRejected;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;

class ApiTokenService
{
    public function __construct(
        private readonly AuditLogger $auditLogger
    ) {}

    /**
     * Issue a read-only API token after verifying credentials
     * and confirming the account's current security state.
     */
    public function issue(
        string $email,
        #[\SensitiveParameter] string $password
    ): NewAccessToken {
        $user = User::query()
            ->where('email', $email)
            ->first();

        if (
            ! $this->isEligible($user) ||
            ! Hash::check($password, $user->password)
        ) {
            $this->rejectCredentials();
        }

        return DB::transaction(function () use ($user): NewAccessToken {
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->first();

            if (
                ! $this->isEligible($lockedUser) ||
                $lockedUser->email !== $user->email ||
                $lockedUser->password !== $user->password ||
                $lockedUser->auth_version !== $user->auth_version ||
                $lockedUser->role !== $user->role
            ) {
                $this->rejectCredentials();
            }

            $issued = $lockedUser->createToken(
                'student-management-api',
                ['read'],
                now()->addDays(7)
            );

            $token = $issued->accessToken;

            // A cancelled insert can still return a token object.
            if (
                ! $token->wasRecentlyCreated ||
                $token->getKey() === null ||
                ! $lockedUser->tokens()->whereKey($token->getKey())->exists()
            ) {
                throw new RuntimeException('API token was not persisted.');
            }

            $this->auditLogger->recordApiTokenIssued($lockedUser);

            return $issued;
        }, 3);
    }

    /**
     * Return false if the authenticated credential is no longer current.
     */
    public function revokeCurrent(User $user): bool
    {
        $current = $user->currentAccessToken();

        if (! $current instanceof PersonalAccessToken || $current->getKey() === null) {
            return false;
        }

        return DB::transaction(function () use ($user, $current): bool {
            // Match the account-first lock order used by other credential changes.
            $owner = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->first();

            if (! $this->isEligible($owner)) {
                return false;
            }

            $token = $owner->tokens()
                ->whereKey($current->getKey())
                ->lockForUpdate()
                ->first();

            if ($token === null || ! hash_equals($token->token, $current->token)) {
                return false;
            }

            if (! $token->delete() || $token->newQuery()->whereKey($current->getKey())->exists()) {
                throw new RuntimeException('API token deletion was not completed.');
            }

            $this->auditLogger->recordApiTokenRevoked($owner);

            return true;
        }, 3);
    }

    /**
     * Determine whether an account may receive API tokens.
     */
    private function isEligible(?User $user): bool
    {
        return $user !== null
            && $user->isActive()
            && ($user->isAdmin() || $user->isStaff());
    }

    /**
     * Reject authentication without disclosing account details.
     */
    private function rejectCredentials(): never
    {
        throw ApiCredentialsRejected::withMessages([
            'email' => ['The provided credentials are invalid.'],
        ]);
    }
}
