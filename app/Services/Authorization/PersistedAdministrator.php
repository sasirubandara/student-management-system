<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

class PersistedAdministrator
{
    /**
     * Reload and authorize an administrator within an active transaction.
     *
     * The account row remains locked until the transaction completes.
     */
    public static function lockAndAuthorize(User $actor): User
    {
        $connection = $actor->getConnection();

        if ($connection->transactionLevel() === 0) {
            throw new LogicException(
                'Persisted administrator authorization requires an active transaction.'
            );
        }

        if (! $actor->exists || $actor->getKey() === null) {
            throw new AuthorizationException(
                'You are not authorized to perform this operation.'
            );
        }

        $persistedActor = $actor->newQuery()
            ->whereKey($actor->getKey())
            ->lockForUpdate()
            ->first();

        if (
            $persistedActor === null
            || ! $persistedActor->isActive()
            || ! $persistedActor->isAdmin()
        ) {
            throw new AuthorizationException(
                'You are not authorized to perform this operation.'
            );
        }

        return $persistedActor;
    }
}
