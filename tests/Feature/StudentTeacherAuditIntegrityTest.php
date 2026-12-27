<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->lifecycleAdmin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->lifecycleRecipient = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->actingAs($this->lifecycleAdmin);
});

function lifecycleProfileData(string $type): array
{
    return [
        $type.'_number' => $type === 'student' ? 'STU-700123' : 'TCH-700123',
        'first_name' => 'Avery',
        'last_name' => 'Example',
        'email' => $type.'@example.org',
        'phone' => '0771234567',
        'date_of_birth' => $type === 'student' ? '2011-04-15' : '1985-04-15',
        ($type === 'student' ? 'enrollment_date' : 'employment_date') => '2024-01-10',
        'status' => 'active',
    ];
}

it('protects profile state and audit history when a lifecycle operation fails', function (
    string $type,
    string $action,
    string $failure
): void {
    $model = $type === 'student' ? Student::class : Teacher::class;
    $payload = lifecycleProfileData($type);
    $target = null;

    if ($action !== 'created') {
        $target = $model::factory()->create($payload);

        if ($action === 'restored') {
            $target->delete();
        }
    } elseif ($type === 'student') {
        unset($payload['status']);
    }

    $event = $type.'.'.$action;
    $original = $target?->refresh()->getRawOriginal();
    $historical = AuditLog::create([
        'event' => $event,
        'user_id' => $this->lifecycleAdmin->id,
        'properties' => ['changed_fields' => ['status']],
        'created_at' => now()->subYear(),
    ]);
    $snapshot = $historical->refresh()->getRawOriginal();
    $cancelled = false;
    $attempted = false;
    $observedWrite = false;
    $inserted = false;

    if ($failure === 'business') {
        $hook = match ($action) {
            'created' => 'creating',
            'updated' => 'updating',
            'archived' => 'deleting',
            'restored' => 'restoring',
        };

        $model::$hook(function (Student|Teacher $record) use (&$cancelled, $payload, $type): bool {
            if ($record->getAttribute($type.'_number') !== $payload[$type.'_number']) {
                return true;
            }

            $cancelled = true;

            return false;
        });
    }

    AuditLog::creating(function (AuditLog $entry) use (
        $event,
        $action,
        $model,
        $target,
        $payload,
        $failure,
        &$attempted,
        &$observedWrite
    ): bool {
        if ($entry->event !== $event) {
            return true;
        }

        $attempted = true;
        $stored = $model::withTrashed()->find($entry->auditable_id);
        $observedWrite = $stored !== null
            && $entry->user_id === $this->lifecycleAdmin->id
            && $entry->auditable_type === $stored->getMorphClass()
            && ($target === null || $target->is($stored))
            && match ($action) {
                'created' => $stored->email === $payload['email'],
                'updated' => $stored->last_name === 'Revised',
                'archived' => $stored->trashed(),
                'restored' => ! $stored->trashed(),
            };

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $entry) use ($event, $failure, &$inserted): void {
        if ($entry->event === $event && $failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($entry->id)->exists();

            throw new RuntimeException('Simulated profile audit failure.');
        }
    });

    $routes = $type.'s.';
    $response = match ($action) {
        'created' => $this->post(route($routes.'store'), $payload),
        'updated' => $this->put(route($routes.'update', $target), [...$payload, 'last_name' => 'Revised']),
        'archived' => $this->delete(route($routes.'destroy', $target)),
        'restored' => $this->post(route($routes.'restore', $target)),
    };

    expect($cancelled)->toBe($failure === 'business')
        ->and($attempted)->toBe($failure !== 'business')
        ->and($observedWrite)->toBe($failure !== 'business')
        ->and($inserted)->toBe($failure === 'after insert');

    if ($target === null) {
        expect($model::withTrashed()->where('email', $payload['email'])->exists())->toBeFalse();
    } else {
        expect($target->refresh()->getRawOriginal())->toBe($original);
    }

    expect(AuditLog::query()->where('event', $event)->sole()->getRawOriginal())->toBe($snapshot);
    $this->assertDatabaseMissing('notifications', ['type' => 'student.created']);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['student', 'teacher'])
    ->with(['created', 'updated', 'archived', 'restored'])
    ->with(['business', 'audit cancellation', 'after insert']);

it('rolls back registration and its audit when a database notification fails after insertion', function (): void {
    $observed = false;
    Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$observed): void {
        if ($event->channel !== 'database' || ($event->notification->event ?? null) !== 'student.created') {
            return;
        }

        $observed = DB::table('notifications')->where('type', 'student.created')->exists()
            && Student::query()->where('email', 'student@example.org')->exists()
            && AuditLog::query()->where('event', 'student.created')->exists();

        throw new RuntimeException('Simulated notification failure.');
    });

    $payload = lifecycleProfileData('student');
    unset($payload['status']);
    $response = $this->post(route('students.store'), $payload);

    expect($observed)->toBeTrue();
    $this->assertDatabaseMissing('students', ['email' => $payload['email']]);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'student.created']);
    $this->assertDatabaseMissing('notifications', ['type' => 'student.created']);
    $response->assertStatus(500)->assertSessionMissing('success');
});

it('links a successful registration to one audit and notifies the intended recipient', function (): void {
    $payload = lifecycleProfileData('student');
    unset($payload['status']);

    $this->post(route('students.store'), $payload)
        ->assertRedirect(route('students.create'))
        ->assertSessionHas('success');

    $student = Student::query()->where('email', $payload['email'])->sole();
    $entry = AuditLog::query()->where('event', 'student.created')->sole();

    expect($entry->user_id)->toBe($this->lifecycleAdmin->id)
        ->and($entry->auditable_id)->toBe($student->id)
        ->and($entry->auditable_type)->toBe($student->getMorphClass())
        ->and($entry->properties)->toBe(['changed_fields' => array_keys($payload)])
        ->and($this->lifecycleRecipient->notifications()->where('type', 'student.created')->count())->toBe(1)
        ->and($this->lifecycleAdmin->notifications()->where('type', 'student.created')->exists())->toBeFalse();
});
