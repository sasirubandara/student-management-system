<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->documentDisk = Storage::fake('student_documents');
    $this->documentAdmin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($this->documentAdmin);
    User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);
    $this->documentStudent = Student::factory()->create();
    $path = 'students/'.$this->documentStudent->id.'/'.Str::uuid().'.pdf';
    $bytes = '%PDF-1.4 original private document';
    $this->documentDisk->put($path, $bytes);
    $this->originalDocument = $this->documentStudent->documents()->create([
        'uploaded_by' => $this->documentAdmin->id,
        'title' => 'Existing record',
        'description' => 'Private description',
        'category' => 'academic',
        'original_name' => 'original.pdf',
        'file_path' => $path,
        'mime_type' => 'application/pdf',
        'file_size' => strlen($bytes),
    ]);
    AuditLog::create([
        'event' => 'student.document_uploaded',
        'user_id' => $this->documentAdmin->id,
        'auditable_type' => $this->originalDocument->getMorphClass(),
        'auditable_id' => $this->originalDocument->id,
        'properties' => ['student_id' => $this->documentStudent->id],
        'created_at' => now()->subMonth(),
    ]);
});

function documentIntegrityUpload(): array
{
    return [
        'title' => 'Private new record',
        'category' => 'consent',
        'description' => 'Confidential notes',
        'file' => UploadedFile::fake()->create('private-upload.pdf', 100, 'application/pdf'),
    ];
}

function documentIntegritySnapshot(): array
{
    $state = [];

    foreach (['student_documents', 'audit_logs', 'notifications'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
    }

    $disk = Storage::disk('student_documents');

    foreach ($disk->allFiles() as $path) {
        $state['files'][$path] = $disk->get($path);
    }

    return $state;
}

it('restores document metadata, bytes, notifications and history on a failed write', function (
    string $action,
    string $failure
): void {
    $before = documentIntegritySnapshot();
    $event = 'student.document_'.$action;
    $cancelled = false;
    $attempted = false;
    $observed = false;
    $inserted = false;

    if ($failure === 'business') {
        $hook = $action === 'uploaded' ? 'creating' : 'deleting';
        StudentDocument::$hook(function () use (&$cancelled): bool {
            $cancelled = true;

            return false;
        });
    }

    AuditLog::creating(function (AuditLog $entry) use ($event, $action, $failure, &$attempted, &$observed): bool {
        if ($entry->event !== $event) {
            return true;
        }

        $attempted = true;
        $document = StudentDocument::query()->find($entry->auditable_id);
        $observed = $entry->user_id === $this->documentAdmin->id
            && $entry->auditable_type === $this->originalDocument->getMorphClass()
            && ($action === 'uploaded'
                ? $document !== null && $this->documentDisk->exists($document->file_path)
                : $document === null && $entry->auditable_id === $this->originalDocument->id
                    && $this->documentDisk->exists($this->originalDocument->file_path));

        return $failure !== 'audit cancellation';
    });

    AuditLog::created(function (AuditLog $entry) use ($event, $failure, &$inserted): void {
        if ($entry->event === $event && $failure === 'after insert') {
            $inserted = AuditLog::query()->whereKey($entry->id)->exists();

            throw new RuntimeException('Simulated document audit failure.');
        }
    });

    $response = $action === 'uploaded'
        ? $this->post(route('students.documents.store', $this->documentStudent), documentIntegrityUpload())
        : $this->delete(route('students.documents.destroy', [$this->documentStudent, $this->originalDocument]));

    expect($cancelled)->toBe($failure === 'business')
        ->and($attempted)->toBe($failure !== 'business')
        ->and($observed)->toBe($failure !== 'business')
        ->and($inserted)->toBe($failure === 'after insert')
        ->and(documentIntegritySnapshot())->toBe($before);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['uploaded', 'deleted'])->with(['business', 'audit cancellation', 'after insert']);

it('removes only the new upload after a database notification has been inserted and fails', function (): void {
    $before = documentIntegritySnapshot();
    $observed = false;
    Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$observed): void {
        if ($event->channel !== 'database' || ($event->notification->event ?? null) !== 'student.document_uploaded') {
            return;
        }

        $observed = DB::table('notifications')->where('type', 'student.document_uploaded')->exists()
            && $this->documentStudent->documents()->count() === 2
            && AuditLog::query()->where('event', 'student.document_uploaded')->count() === 2
            && count($this->documentDisk->allFiles()) === 2;

        throw new RuntimeException('Simulated notification failure.');
    });

    $this->post(route('students.documents.store', $this->documentStudent), documentIntegrityUpload())
        ->assertStatus(500)->assertSessionMissing('success');

    expect($observed)->toBeTrue()
        ->and(documentIntegritySnapshot())->toBe($before);
});

it('keeps private files consistent with the outer transaction outcome', function (
    string $action,
    string $outcome
): void {
    $before = documentIntegritySnapshot();
    $level = DB::transactionLevel();
    $originalPath = $this->originalDocument->file_path;
    DB::beginTransaction();

    try {
        $response = $action === 'uploaded'
            ? $this->post(route('students.documents.store', $this->documentStudent), documentIntegrityUpload())
            : $this->delete(route('students.documents.destroy', [$this->documentStudent, $this->originalDocument]));

        $response->assertSessionHasNoErrors()->assertRedirect();
        expect($this->documentStudent->documents()->count())->toBe($action === 'uploaded' ? 2 : 0)
            ->and(AuditLog::query()->count())->toBe(count($before['audit_logs']) + 1);
        $originalStillPresent = $this->documentDisk->exists($originalPath);

        if ($outcome === 'commit') {
            DB::commit();
        }
    } finally {
        if (DB::transactionLevel() > $level) {
            DB::rollBack($level);
        }
    }

    expect(DB::transactionLevel())->toBe($level);

    if ($outcome === 'rollback') {
        expect(documentIntegritySnapshot())->toBe($before);
    } elseif ($action === 'deleted') {
        $this->documentDisk->assertMissing($originalPath);
        $this->assertModelMissing($this->originalDocument);
        $this->assertDatabaseHas('audit_logs', ['event' => 'student.document_deleted']);
    } else {
        $new = $this->documentStudent->documents()->where('category', 'consent')->sole();
        $this->documentDisk->assertExists($new->file_path);
        $this->assertDatabaseHas('notifications', ['type' => 'student.document_uploaded']);
    }

    expect($originalStillPresent)->toBeTrue();
})->with(['uploaded', 'deleted'])->with(['commit', 'rollback']);

it('removes a partial private file when storage fails before returning its path', function (string $failure): void {
    $before = documentIntegritySnapshot();
    $disk = $this->documentDisk;
    $proxy = Mockery::mock($disk)->makePartial();
    $partial = false;
    $proxy->shouldReceive('putFileAs')->once()->andReturnUsing(
        function ($directory, $file, $filename) use ($disk, $failure, &$partial): bool {
            $partial = $disk->put($directory.'/'.$filename, 'incomplete bytes');

            if ($failure === 'exception') {
                throw new RuntimeException('Simulated interrupted storage.');
            }

            return false;
        }
    );
    Storage::set('student_documents', $proxy);

    $this->post(route('students.documents.store', $this->documentStudent), documentIntegrityUpload())
        ->assertStatus(500)->assertSessionMissing('success');

    expect($partial)->toBeTrue()
        ->and(documentIntegritySnapshot())->toBe($before);
})->with(['false return', 'exception']);

it('keeps cleanup diagnostics free of private paths and storage exception text', function (string $action): void {
    Log::spy();
    $proxy = Mockery::mock($this->documentDisk)->makePartial();
    $proxy->shouldReceive('delete')->once()->andThrow(new RuntimeException('Private path private-upload.pdf'));
    Storage::set('student_documents', $proxy);

    if ($action === 'upload') {
        AuditLog::creating(fn (AuditLog $entry): bool => $entry->event !== 'student.document_uploaded');
        $this->post(route('students.documents.store', $this->documentStudent), documentIntegrityUpload())
            ->assertStatus(500)->assertSessionMissing('success');
        $this->assertDatabaseCount('student_documents', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $message = 'Student document upload cleanup failed.';
    } else {
        $this->delete(route('students.documents.destroy', [$this->documentStudent, $this->originalDocument]))
            ->assertRedirect()->assertSessionHas('warning')->assertSessionMissing('success');
        $this->assertModelMissing($this->originalDocument);
        $this->assertDatabaseHas('audit_logs', ['event' => 'student.document_deleted']);
        $message = 'Student document file cleanup failed.';
    }

    $this->documentDisk->assertExists($this->originalDocument->file_path);
    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $text, array $context = []) use ($message): bool {
        return $text === $message
            && array_diff_key($context, array_flip(['student_id', 'student_document_id'])) === []
            && ($context['student_id'] ?? null) === $this->documentStudent->id
            && (! array_key_exists('student_document_id', $context) || $context['student_document_id'] === $this->originalDocument->id);
    });
})->with(['upload', 'delete']);
