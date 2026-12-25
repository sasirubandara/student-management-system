<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;

class ApiTokenService
{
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

            return $lockedUser->createToken(
                'student-management-api',
                ['read'],
                now()->addDays(7)
            );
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
        throw ValidationException::withMessages([
            'email' => ['The provided credentials are invalid.'],
        ]);
    }
}
