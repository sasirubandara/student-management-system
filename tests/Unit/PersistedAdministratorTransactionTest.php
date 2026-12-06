<?php

use App\Models\User;
use App\Services\Authorization\PersistedAdministrator;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

it('requires an active database transaction for persisted administrator authorization', function (): void {
    $actor = new User([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    expect(DB::transactionLevel())->toBe(0);

    expect(fn () => PersistedAdministrator::lockAndAuthorize(
        $actor
    ))->toThrow(
        LogicException::class,
        'Persisted administrator authorization requires an active transaction.'
    );

    expect(DB::transactionLevel())->toBe(0);
});
