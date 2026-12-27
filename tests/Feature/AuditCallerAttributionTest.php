<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $admin = ['role' => User::ROLE_ADMIN, 'is_active' => true];
    $this->initiator = User::factory()->create($admin);
    $this->alternate = User::factory()->create($admin);
    $this->actingAs($this->initiator, 'web');
    $this->untrustedIdentity = [
        'actor_id' => $this->alternate->id,
        'user_id' => $this->alternate->id,
    ];
});

dataset('audit caller guard states', ['unchanged', 'replaced', 'cleared']);

// Install only after fixture creation. Change the guard between the write and its audit.
function observeAuditCaller(string $model, string $hook, string $state, User $alternate): Closure
{
    $writes = [];

    $model::$hook(function (Model $subject) use (&$writes, $state, $alternate): void {
        // Deactivation also advances the authentication version in a second write.
        if ($writes !== []) {
            return;
        }

        $guard = Auth::guard('web');
        $before = $guard->id();

        if ($state === 'replaced') {
            $guard->setUser($alternate);
        } elseif ($state === 'cleared') {
            $guard->forgetUser();
        }

        $writes[] = [$subject->getMorphClass(), $subject->getKey(), $before, $guard->id()];
    });

    return function (string $event, Model $target, User $actor) use (&$writes, $state, $alternate): void {
        $after = match ($state) {
            'unchanged' => $actor->id,
            'replaced' => $alternate->id,
            'cleared' => null,
        };

        expect($writes)->toBe([[$target->getMorphClass(), $target->getKey(), $actor->id, $after]]);

        $entry = AuditLog::query()->where('event', $event)->sole();

        expect($entry->auditable_type)->toBe($target->getMorphClass())
            ->and($entry->auditable_id)->toBe($target->getKey())
            ->and($entry->user_id)->toBe($actor->id);
    };
}

it('credits the administrator who initiated staff creation', function (string $state): void {
    $verify = observeAuditCaller(User::class, 'created', $state, $this->alternate);
    $email = 'new-staff@example.org';

    $this->post(route('users.store'), [
        ...$this->untrustedIdentity,
        'name' => 'New Staff',
        'email' => $email,
        'password' => 'StaffPassword123!',
        'password_confirmation' => 'StaffPassword123!',
    ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

    $target = User::query()->where('email', $email)->sole();
    expect($target->role)->toBe(User::ROLE_STAFF);
    $verify('user.created', $target, $this->initiator);
})->with('audit caller guard states');

it('keeps the acting administrator distinct from the modified account', function (string $field, string $state): void {
    $target = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $verify = observeAuditCaller(User::class, 'updated', $state, $this->alternate);
    [$route, $event, $value] = match ($field) {
        'role' => ['users.role.update', 'user.role_updated', User::ROLE_ADMIN],
        'is_active' => ['users.status.update', 'user.status_updated', false],
    };

    $this->patch(route($route, $target), [...$this->untrustedIdentity, $field => $value])
        ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

    expect($target->refresh()->getAttribute($field))->toBe($value);
    $verify($event, $target, $this->initiator);
})->with(['role', 'is_active'])->with('audit caller guard states');

it('preserves the self-demotion redirect and actor after an authentication context change', function (string $state): void {
    $verify = observeAuditCaller(User::class, 'updated', $state, $this->alternate);

    $this->patch(route('users.role.update', $this->initiator), [
        ...$this->untrustedIdentity,
        'role' => User::ROLE_STAFF,
    ])->assertRedirect(route('students.index'))->assertSessionHasNoErrors()->assertSessionHas('success');

    $target = $this->initiator->fresh();
    expect($target->role)->toBe(User::ROLE_STAFF)
        ->and($this->alternate->fresh()->role)->toBe(User::ROLE_ADMIN);
    $verify('user.role_updated', $target, $this->initiator);
})->with('audit caller guard states');

it('preserves the initiating profile administrator through lifecycle writes', function (
    string $type,
    string $action,
    string $state
): void {
    $model = $type === 'student' ? Student::class : Teacher::class;
    $payload = [
        $type.'_number' => $type === 'student' ? 'STU-700123' : 'TCH-700123',
        'first_name' => 'Avery',
        'last_name' => 'Example',
        'email' => $type.'@example.org',
        'phone' => '0771234567',
        'date_of_birth' => $type === 'student' ? '2011-04-15' : '1985-04-15',
        ($type === 'student' ? 'enrollment_date' : 'employment_date') => '2024-01-10',
        'status' => 'active',
    ];
    $target = null;

    if ($action !== 'created') {
        $target = $model::factory()->create($payload);

        if ($action === 'restored') {
            $target->delete();
        }
    } elseif ($type === 'student') {
        unset($payload['status']);
    }

    $hook = $action === 'archived' ? 'deleted' : $action;
    $verify = observeAuditCaller($model, $hook, $state, $this->alternate);
    $routes = $type.'s.';
    $input = $this->untrustedIdentity;
    $response = match ($action) {
        'created' => $this->post(route($routes.'store'), [...$payload, ...$input]),
        'updated' => $this->put(route($routes.'update', $target), [...$payload, ...$input, 'last_name' => 'Revised']),
        'archived' => $this->delete(route($routes.'destroy', $target), $input),
        'restored' => $this->post(route($routes.'restore', $target), $input),
    };

    $response->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
    $target ??= $model::query()->where('email', $payload['email'])->sole();
    expect($target->refresh()->trashed())->toBe($action === 'archived');

    if ($action === 'updated') {
        expect($target->last_name)->toBe('Revised');
    }

    $verify($type.'.'.$action, $target, $this->initiator);
})->with(['student', 'teacher'])
    ->with(['created', 'updated', 'archived', 'restored'])
    ->with('audit caller guard states');

it('keeps document attribution tied to the requesting administrator', function (string $action, string $state): void {
    $disk = Storage::fake('student_documents');
    $student = Student::factory()->create();
    $input = [...$this->untrustedIdentity, 'uploaded_by' => $this->alternate->id];

    if ($action === 'uploaded') {
        $verify = observeAuditCaller(StudentDocument::class, 'created', $state, $this->alternate);
        $this->post(route('students.documents.store', $student), [
            ...$input,
            'title' => 'Private record',
            'category' => 'consent',
            'file' => UploadedFile::fake()->create('record.pdf', 100, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $document = $student->documents()->sole();
        expect($document->uploaded_by)->toBe($this->initiator->id);
        $disk->assertExists($document->file_path);
    } else {
        $path = 'students/'.$student->id.'/'.Str::uuid().'.pdf';
        $bytes = '%PDF-1.4 private record';
        $disk->put($path, $bytes);
        $document = $student->documents()->create([
            'uploaded_by' => $this->alternate->id,
            'title' => 'Existing record',
            'category' => 'academic',
            'original_name' => 'record.pdf',
            'file_path' => $path,
            'mime_type' => 'application/pdf',
            'file_size' => strlen($bytes),
        ]);
        $verify = observeAuditCaller(StudentDocument::class, 'deleted', $state, $this->alternate);
        $this->delete(route('students.documents.destroy', [$student, $document]), $input)
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertModelMissing($document);
    }

    $verify('student.document_'.$action, $document, $this->initiator);
})->with(['uploaded', 'deleted'])->with('audit caller guard states');
