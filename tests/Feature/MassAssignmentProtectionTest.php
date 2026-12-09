<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;

dataset('academic identity models', [
    'student' => [Student::class],
    'teacher' => [Teacher::class],
]);

dataset('protected academic identity attributes', [
    'primary key' => ['id'],
    'creation timestamp' => ['created_at'],
    'modification timestamp' => ['updated_at'],
    'soft deletion timestamp' => ['deleted_at'],
]);

dataset('academic persistence boundaries', [
    'student registration and update' => [
        Student::class,
        'students',
        'student_number',
        'enrollment_date',
        User::ROLE_STAFF,
        'student',
    ],
    'teacher registration and update' => [
        Teacher::class,
        'teachers',
        'teacher_number',
        'employment_date',
        User::ROLE_ADMIN,
        'teacher',
    ],
]);

it('excludes protected identity attributes from academic model mass assignment', function (
    string $modelClass,
    string $attribute
): void {
    $model = new $modelClass;

    expect($model->isFillable($attribute))
        ->toBeFalse();
})->with('academic identity models')
    ->with('protected academic identity attributes');

it('preserves protected academic attributes during ordinary model updates', function (
    string $modelClass
): void {
    $record = $modelClass::factory()->create([
        'first_name' => 'Original Name',
    ]);

    $originalId = $record->getKey();

    $originalCreatedAt = $record->getRawOriginal(
        'created_at'
    );

    $record->update([
        'first_name' => 'Updated Name',
    ]);

    $record->refresh();

    expect($record->getKey())
        ->toBe($originalId);

    expect($record->first_name)
        ->toBe('Updated Name');

    expect($record->getRawOriginal('created_at'))
        ->toBe($originalCreatedAt);

    expect($record->trashed())
        ->toBeFalse();
})->with('academic identity models');

it('excludes protected account metadata from user mass assignment', function (
    string $attribute
): void {
    $user = new User;

    expect($user->isFillable($attribute))
        ->toBeFalse();
})->with([
    'primary key' => ['id'],
    'remember credentials' => ['remember_token'],
    'email verification timestamp' => ['email_verified_at'],
    'creation timestamp' => ['created_at'],
    'modification timestamp' => ['updated_at'],
]);

it('initializes staff account security metadata using application defaults', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'Synthetic Staff Account',
            'email' => 'synthetic-staff@example.test',
            'password' => 'SyntheticPassword123!',
            'password_confirmation' => 'SyntheticPassword123!',
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    $user = User::query()
        ->where('email', 'synthetic-staff@example.test')
        ->sole();

    expect($user->role)
        ->toBe(User::ROLE_STAFF);

    expect($user->is_active)
        ->toBeTrue();

    expect($user->auth_version)
        ->toBe(1);

    expect($user->getRawOriginal('remember_token'))
        ->toBeNull();

    expect($user->getRememberToken())
        ->toBe('');

    expect($user->email_verified_at)
        ->toBeNull();

    expect($user->created_at)
        ->not->toBeNull();

    expect($user->updated_at)
        ->not->toBeNull();

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'user.created',
        'user_id' => $admin->getKey(),
        'auditable_id' => $user->getKey(),
    ]);
});

it('preserves server-controlled security metadata during staff account creation', function (): void {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'is_active' => true,
    ]);

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'Synthetic Staff Member',
            'email' => 'protected-staff@example.test',
            'password' => 'SyntheticPassword123!',
            'password_confirmation' => 'SyntheticPassword123!',

            // Application-controlled account attributes.
            'is_active' => false,
            'auth_version' => 25,
            'remember_token' => 'synthetic-token',
            'email_verified_at' => '2020-01-01 00:00:00',
            'created_at' => '2020-01-01 00:00:00',
            'updated_at' => '2020-01-01 00:00:00',
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    $user = User::query()
        ->where('email', 'protected-staff@example.test')
        ->sole();

    expect($user->role)
        ->toBe(User::ROLE_STAFF);

    expect($user->is_active)
        ->toBeTrue();

    expect($user->auth_version)
        ->toBe(1);

    expect($user->getRawOriginal('remember_token'))
        ->toBeNull();

    expect($user->getRememberToken())
        ->toBe('');

    expect($user->email_verified_at)
        ->toBeNull();

    expect($user->created_at->toDateString())
        ->toBe(now()->toDateString());

    expect($user->updated_at->toDateString())
        ->toBe(now()->toDateString());

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'user.created',
        'user_id' => $admin->getKey(),
        'auditable_id' => $user->getKey(),
    ]);
});

it('preserves server-controlled identity and lifecycle attributes during academic registration', function (
    string $modelClass,
    string $resource,
    string $numberField,
    string $dateField,
    string $role,
    string $auditPrefix
): void {
    $actor = User::factory()->create([
        'role' => $role,
        'is_active' => true,
    ]);

    $number = 'SEC-REG-001';

    $suppliedId = 987654;

    $suppliedTimestamp = '2000-01-01 00:00:00';

    $payload = [
        $numberField => $number,
        'first_name' => 'Synthetic',
        'last_name' => 'Record',
        $dateField => '2026-01-15',
        'status' => 'active',

        // Server-controlled attributes.
        'id' => $suppliedId,
        'created_at' => $suppliedTimestamp,
        'updated_at' => $suppliedTimestamp,
        'deleted_at' => $suppliedTimestamp,
    ];

    $originalCount = $modelClass::withTrashed()->count();

    $this->freezeTime();

    $response = $this->actingAs($actor)
        ->post(route($resource.'.store'), $payload)
        ->assertSessionHasNoErrors();

    $record = $modelClass::withTrashed()
        ->where($numberField, $number)
        ->sole();

    $expectedRedirect = $resource === 'students'
        ? route('students.create')
        : route('teachers.show', $record);

    $response->assertRedirect($expectedRedirect);

    expect($record->getKey())
        ->not->toBe($suppliedId);

    expect($record->first_name)
        ->toBe('Synthetic');

    expect($record->last_name)
        ->toBe('Record');

    expect($record->getRawOriginal('created_at'))
        ->toBe(now()->toDateTimeString());

    expect($record->getRawOriginal('updated_at'))
        ->toBe(now()->toDateTimeString());

    expect($record->getRawOriginal('deleted_at'))
        ->toBeNull();

    expect($record->trashed())
        ->toBeFalse();

    expect($modelClass::withTrashed()->count())
        ->toBe($originalCount + 1);

    $this->assertDatabaseMissing($resource, [
        'id' => $suppliedId,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'event' => $auditPrefix.'.created',
        'user_id' => $actor->getKey(),
        'auditable_type' => $record->getMorphClass(),
        'auditable_id' => $record->getKey(),
    ]);
})->with('academic persistence boundaries');

it('preserves server-controlled identity and lifecycle attributes during academic updates', function (
    string $modelClass,
    string $resource,
    string $numberField,
    string $dateField,
    string $role,
    string $auditPrefix
): void {
    $actor = User::factory()->create([
        'role' => $role,
        'is_active' => true,
    ]);

    $this->freezeTime();

    $record = $modelClass::factory()->create([
        $numberField => 'SEC-UPD-001',
        'first_name' => 'Original',
        'last_name' => 'Record',
        $dateField => '2026-01-15',
        'status' => 'active',
    ]);

    $otherRecord = $modelClass::factory()->create([
        $numberField => 'SEC-UPD-002',
        'status' => 'active',
    ]);

    $originalId = $record->getKey();

    $originalCreatedAt = $record->getRawOriginal(
        'created_at'
    );

    $originalOtherAttributes = $otherRecord->fresh()->getAttributes();

    ksort($originalOtherAttributes);

    $originalCount = $modelClass::withTrashed()->count();

    $this->travel(1)->minutes();

    $payload = [
        $numberField => $record->{$numberField},
        'first_name' => 'Updated',
        'last_name' => 'Record',
        $dateField => '2026-01-15',
        'status' => 'active',

        // Server-controlled attributes.
        'id' => $otherRecord->getKey(),
        'created_at' => '2000-01-01 00:00:00',
        'updated_at' => '2000-01-01 00:00:00',
        'deleted_at' => '2000-01-01 00:00:00',
    ];

    $this->actingAs($actor)
        ->put(route($resource.'.update', $record), $payload)
        ->assertRedirect(route($resource.'.show', $record))
        ->assertSessionHasNoErrors();

    $record = $modelClass::withTrashed()
        ->findOrFail($originalId);

    expect($record->getKey())
        ->toBe($originalId);

    expect($record->first_name)
        ->toBe('Updated');

    expect($record->getRawOriginal('created_at'))
        ->toBe($originalCreatedAt);

    expect($record->getRawOriginal('updated_at'))
        ->toBe(now()->toDateTimeString());

    expect($record->getRawOriginal('deleted_at'))
        ->toBeNull();

    expect($record->trashed())
        ->toBeFalse();

    $currentOtherAttributes = $otherRecord->fresh()->getAttributes();

    ksort($currentOtherAttributes);

    expect($currentOtherAttributes)
        ->toBe($originalOtherAttributes);

    expect($modelClass::withTrashed()->count())
        ->toBe($originalCount);

    $auditLog = AuditLog::query()
        ->where('event', $auditPrefix.'.updated')
        ->where('auditable_id', $originalId)
        ->sole();

    expect($auditLog->user_id)
        ->toBe($actor->getKey());

    expect($auditLog->properties['changed_fields'])
        ->toContain('first_name')
        ->not->toContain('id')
        ->not->toContain('created_at')
        ->not->toContain('deleted_at');

    $this->travelBack();
})->with('academic persistence boundaries');
