<?php

use App\Models\User;
use App\Services\Authorization\PersistedAdministrator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

it('authorizes a persisted active administrator within a transaction', function (): void {
    $administrator = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $authorizedActor = DB::transaction(
        fn () => PersistedAdministrator::lockAndAuthorize(
            $administrator
        )
    );

    expect($authorizedActor)
        ->toBeInstanceOf(User::class)
        ->not->toBe($administrator);

    expect($authorizedActor->getKey())
        ->toBe($administrator->getKey());

    expect($authorizedActor->isAdmin())->toBeTrue();

    expect($authorizedActor->isActive())->toBeTrue();
});

it('rejects persisted accounts without active administrator permissions', function (
    string $role,
    bool $active
): void {
    $actor = User::factory()->create([
        'role' => $role,
        'is_active' => $active,
    ]);

    expect(fn () => DB::transaction(
        fn () => PersistedAdministrator::lockAndAuthorize(
            $actor
        )
    ))->toThrow(AuthorizationException::class);
})->with([
    'active staff' => [User::ROLE_STAFF, true],
    'inactive staff' => [User::ROLE_STAFF, false],
    'inactive administrator' => [User::ROLE_ADMIN, false],
    'active unsupported role' => ['unsupported-role', true],
    'inactive unsupported role' => ['unsupported-role', false],
]);

it('rejects an administrator whose persisted eligibility has changed', function (
    array $changes
): void {
    $actor = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    User::query()
        ->whereKey($actor->getKey())
        ->update($changes);

    expect($actor->isAdmin())->toBeTrue();

    expect($actor->isActive())->toBeTrue();

    expect(fn () => DB::transaction(
        fn () => PersistedAdministrator::lockAndAuthorize(
            $actor
        )
    ))->toThrow(AuthorizationException::class);
})->with([
    'deactivated account' => [
        ['is_active' => false],
    ],
    'demoted account' => [
        ['role' => User::ROLE_STAFF],
    ],
]);

it('rejects an unsaved administrator account', function (): void {
    $actor = User::factory()->make([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    expect(fn () => DB::transaction(
        fn () => PersistedAdministrator::lockAndAuthorize(
            $actor
        )
    ))->toThrow(AuthorizationException::class);
});

it('rejects an administrator whose persisted account is missing', function (): void {
    $actor = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    User::query()
        ->whereKey($actor->getKey())
        ->delete();

    expect($actor->exists)->toBeTrue();

    expect(fn () => DB::transaction(
        fn () => PersistedAdministrator::lockAndAuthorize(
            $actor
        )
    ))->toThrow(AuthorizationException::class);
});

it('returns current persisted attributes for the authorized administrator', function (): void {
    $actor = User::factory()->create([
        'name' => 'Original Administrator',
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    User::query()
        ->whereKey($actor->getKey())
        ->update([
            'name' => 'Updated Administrator',
        ]);

    $authorizedActor = DB::transaction(
        fn () => PersistedAdministrator::lockAndAuthorize(
            $actor
        )
    );

    expect($authorizedActor->name)
        ->toBe('Updated Administrator');

    expect($actor->name)
        ->toBe('Original Administrator');

    expect($authorizedActor->getKey())
        ->toBe($actor->getKey());
});

it('rejects unauthorized actors without leaving an additional transaction open', function (): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $originalTransactionLevel = DB::transactionLevel();

    expect(fn () => DB::transaction(
        fn () => PersistedAdministrator::lockAndAuthorize(
            $staff
        )
    ))->toThrow(AuthorizationException::class);

    expect(DB::transactionLevel())
        ->toBe($originalTransactionLevel);
});
