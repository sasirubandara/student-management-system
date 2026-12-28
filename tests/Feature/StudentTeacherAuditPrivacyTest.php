<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Services\AuditLogger;

beforeEach(function (): void {
    $this->profileAdmin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($this->profileAdmin);
});

function auditProfilePayload(string $type): array
{
    $student = $type === 'student';

    return [
        $type.'_number' => $student ? 'STU-600123' : 'TCH-600123',
        'first_name' => 'Avery',
        'last_name' => 'Example',
        'email' => $type.'@example.org',
        'phone' => '0771234567',
        'date_of_birth' => $student ? '2011-04-15' : '1985-04-15',
        ($student ? 'enrollment_date' : 'employment_date') => '2024-01-10',
        'status' => 'active',
    ];
}

function assertProfileAudit(string $event, Student|Teacher $target, User $actor, array $fields): void
{
    $entry = AuditLog::query()->where('event', $event)->sole();

    expect($entry->user_id)->toBe($actor->getKey())
        ->and($entry->auditable_type)->toBe($target->getMorphClass())
        ->and($entry->auditable_id)->toBe($target->getKey())
        ->and($entry->ip_address)->toBeNull()
        ->and($entry->user_agent)->toBeNull()
        ->and(array_keys($entry->properties))->toBe(['changed_fields']);

    $actual = $entry->properties['changed_fields'];
    expect(array_is_list($actual))->toBeTrue();
    sort($actual);
    sort($fields);
    expect($actual)->toBe($fields);
}

it('limits profile lifecycle properties to recognized field names for that event', function (
    string $type,
    string $action
): void {
    $profile = auditProfilePayload($type);
    $target = $type === 'student' ? Student::factory()->create($profile) : Teacher::factory()->create($profile);
    $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $event = $type.'.'.$action;
    $lifecycle = in_array($action, ['archived', 'restored'], true);
    $fields = $lifecycle ? ['deleted_at'] : [$type.'_number', 'email', 'date_of_birth'];

    app(AuditLogger::class)->record($event, $target, [
        'changed_fields' => [
            ...$fields,
            $lifecycle ? 'email' : 'deleted_at',
            $type === 'student' ? 'teacher_number' : 'student_number',
            $profile['email'],
            ['phone' => $profile['phone']],
            $fields[0],
        ],
        'changes' => ['email' => ['old' => 'original@example.org', 'new' => $profile['email']]],
        'snapshot' => $profile,
        'notes' => 'Private profile notes',
    ], $actor);

    assertProfileAudit($event, $target, $actor, $fields);
})->with(['student', 'teacher'])->with(['created', 'updated', 'archived', 'restored']);

it('discards a scalar profile field list without losing the event', function (string $type): void {
    $event = $type.'.updated';

    app(AuditLogger::class)->record($event, properties: ['changed_fields' => 'private@example.org']);

    $entry = AuditLog::query()->where('event', $event)->sole();
    expect($entry->properties)->toBe([])
        ->and($entry->user_id)->toBe($this->profileAdmin->id);
})->with(['student', 'teacher']);

it('records only submitted validated field names on profile creation', function (string $type): void {
    $payload = auditProfilePayload($type);

    if ($type === 'student') {
        unset($payload['status']);
    }

    $this->post(route($type.'s.store'), [...$payload, 'notes' => 'Private registration notes'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $model = $type === 'student' ? Student::class : Teacher::class;
    $target = $model::query()->where('email', $payload['email'])->sole();

    assertProfileAudit($type.'.created', $target, $this->profileAdmin, array_keys($payload));
})->with(['student', 'teacher']);

it('persists personal edits while auditing only dirty field names', function (string $type): void {
    $payload = auditProfilePayload($type);
    $target = $type === 'student' ? Student::factory()->create($payload) : Teacher::factory()->create($payload);
    $changes = ['last_name' => 'Revised', 'email' => 'updated@example.org', 'phone' => null];

    $this->put(route($type.'s.update', $target), [...$payload, ...$changes])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route($type.'s.show', $target));

    expect($target->refresh()->only(array_keys($changes)))->toBe($changes);
    assertProfileAudit($type.'.updated', $target, $this->profileAdmin, array_keys($changes));
})->with(['student', 'teacher']);

it('does not audit unchanged personal details', function (string $type): void {
    $payload = auditProfilePayload($type);
    $target = $type === 'student' ? Student::factory()->create($payload) : Teacher::factory()->create($payload);

    $this->put(route($type.'s.update', $target), $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect(route($type.'s.show', $target));

    $this->assertDatabaseMissing('audit_logs', ['event' => $type.'.updated']);
})->with(['student', 'teacher']);

it('records only the deletion marker when archiving or restoring a profile', function (
    string $type,
    string $action
): void {
    $payload = auditProfilePayload($type);
    $target = $type === 'student' ? Student::factory()->create($payload) : Teacher::factory()->create($payload);

    if ($action === 'archived') {
        $this->delete(route($type.'s.destroy', $target))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route($type.'s.index'));
        $this->assertSoftDeleted($target);
    } else {
        $target->delete();
        $this->post(route($type.'s.restore', $target))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route($type.'s.show', $target));
        $this->assertNotSoftDeleted($target);
    }

    assertProfileAudit($type.'.'.$action, $target, $this->profileAdmin, ['deleted_at']);
})->with(['student', 'teacher'])->with(['archived', 'restored']);
