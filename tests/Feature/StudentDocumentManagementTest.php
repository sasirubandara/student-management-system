<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Documents\StudentDocumentPath;
use App\Services\NotificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function makeStudentDocumentTestUser(string $role): User
{
    return User::factory()->create([
        'role' => $role,
    ]);
}

function createStudentDocumentTestRecord(
    Student $student,
    User $user
): StudentDocument {
    $path = 'students/'.$student->getKey()
        .'/'.Str::uuid().'.pdf';

    Storage::disk('student_documents')->put(
        $path,
        '%PDF-1.4 test document content'
    );

    return $student->documents()->create([
        'uploaded_by' => $user->getKey(),
        'title' => 'Student Transcript',
        'category' => 'academic',
        'original_name' => 'student-transcript.pdf',
        'file_path' => $path,
        'mime_type' => 'application/pdf',
        'file_size' => 32,
        'description' => 'Academic transcript test document',
    ]);
}

beforeEach(function () {
    Storage::fake('student_documents');
});

it('allows authorized users to view student documents', function () {
    $staff = makeStudentDocumentTestUser('staff');

    $student = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $student,
        $staff
    );

    $response = $this->actingAs($staff)
        ->get(route('students.documents.index', $student));

    $response->assertOk();

    $response->assertSee('Student Transcript');
    $response->assertSee('student-transcript.pdf');
});

it('allows staff to upload student documents', function () {
    $staff = makeStudentDocumentTestUser('staff');

    $student = Student::factory()->create();

    $file = UploadedFile::fake()->create(
        'academic-record.pdf',
        100,
        'application/pdf'
    );

    $response = $this->actingAs($staff)
        ->post(
            route('students.documents.store', $student),
            [
                'title' => 'Academic Record',
                'category' => 'academic',
                'description' => 'Test academic document',
                'file' => $file,
            ]
        );

    $response->assertRedirect(
        route('students.documents.index', $student)
    );

    $document = StudentDocument::where(
        'student_id',
        $student->getKey()
    )->firstOrFail();

    expect($document->uploaded_by)->toBe($staff->getKey());

    expect($document->original_name)
        ->toBe('academic-record.pdf');

    Storage::disk('student_documents')
        ->assertExists($document->file_path);

    $auditLog = AuditLog::query()
        ->where('event', 'student.document_uploaded')
        ->where('auditable_type', $document->getMorphClass())
        ->where('auditable_id', $document->getKey())
        ->firstOrFail();

    expect($auditLog->user_id)->toBe($staff->getKey());

    expect($auditLog->properties['student_id'])
        ->toBe($student->getKey());

    expect($auditLog->properties['category'])->toBe('academic');
    expect($auditLog->properties['mime_type'])->toBe('application/pdf');

    expect(array_keys($auditLog->properties))
        ->toEqualCanonicalizing([
            'student_id',
            'category',
            'mime_type',
            'file_size',
        ]);
});

it('notifies other active users when a student document is uploaded', function () {
    $staff = makeStudentDocumentTestUser('staff');

    $recipient = makeStudentDocumentTestUser('admin');

    $inactiveUser = User::factory()->create([
        'is_active' => false,
    ]);

    $unauthorizedUser = User::factory()->create([
        'role' => 'viewer',
        'is_active' => true,
    ]);

    $student = Student::factory()->create([
        'first_name' => 'Alex',
        'last_name' => 'Perera',
    ]);

    $file = UploadedFile::fake()->create(
        'academic-record.pdf',
        100,
        'application/pdf'
    );

    $response = $this->actingAs($staff)
        ->post(route('students.documents.store', $student), [
            'title' => 'Academic Record',
            'category' => 'academic',
            'description' => 'Test academic document',
            'file' => $file,
        ]);

    $response->assertRedirect(
        route('students.documents.index', $student)
    );

    $document = StudentDocument::query()
        ->where('student_id', $student->getKey())
        ->firstOrFail();

    Storage::disk('student_documents')
        ->assertExists($document->file_path);

    // Verify that another active user received the notification.
    $notification = $recipient->notifications()
        ->where('type', 'student.document_uploaded')
        ->firstOrFail();

    expect($notification->data)->toMatchArray([
        'event' => 'student.document_uploaded',
        'title' => 'Student document uploaded',
        'message' => 'A new academic document titled "Academic Record" was uploaded for Alex Perera.',
        'url' => route('students.documents.index', $student),
        'icon' => 'file-up',
    ]);

    // The notification must not expose the private file path.
    expect(json_encode($notification->data))
        ->not->toContain($document->file_path);

    // The uploader must not receive their own notification.
    expect(
        $staff->notifications()
            ->where('type', 'student.document_uploaded')
            ->exists()
    )->toBeFalse();

    // Inactive users must not receive notifications.
    expect(
        $inactiveUser->notifications()
            ->where('type', 'student.document_uploaded')
            ->exists()
    )->toBeFalse();

    expect(
        $unauthorizedUser->notifications()
            ->where('type', 'student.document_uploaded')
            ->exists()
    )->toBeFalse();
});

it('rejects unsupported document file types', function () {
    $staff = makeStudentDocumentTestUser('staff');

    $student = Student::factory()->create();

    $file = UploadedFile::fake()->create(
        'document.txt',
        100,
        'text/plain'
    );

    $response = $this->actingAs($staff)
        ->post(
            route('students.documents.store', $student),
            [
                'title' => 'Unsupported Document',
                'category' => 'other',
                'file' => $file,
            ]
        );

    $response->assertSessionHasErrors('file');

    expect(
        StudentDocument::where('student_id', $student->getKey())->count()
    )->toBe(0);

    expect(
        Storage::disk('student_documents')->allFiles()
    )->toBeEmpty();

    expect(
        AuditLog::query()
            ->where('event', 'student.document_uploaded')
            ->exists()
    )->toBeFalse();

    $this->assertDatabaseCount('notifications', 0);
});

it('rejects documents larger than 5 MB', function () {
    $staff = makeStudentDocumentTestUser('staff');

    $student = Student::factory()->create();

    $file = UploadedFile::fake()->create(
        'large-document.pdf',
        5121,
        'application/pdf'
    );

    $response = $this->actingAs($staff)
        ->post(
            route('students.documents.store', $student),
            [
                'title' => 'Large Document',
                'category' => 'academic',
                'file' => $file,
            ]
        );

    $response->assertSessionHasErrors('file');

    expect(
        StudentDocument::where('student_id', $student->getKey())->count()
    )->toBe(0);
});

it('allows authorized users to download student documents', function () {
    $staff = makeStudentDocumentTestUser('staff');

    $student = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $student,
        $staff
    );

    $response = $this->actingAs($staff)->get(
        route('students.documents.download', [
            'student' => $student,
            'document' => $document,
        ])
    );

    $response->assertDownload('student-transcript.pdf');
});

it('prevents downloading another students document', function () {
    $staff = makeStudentDocumentTestUser('staff');

    $studentOne = Student::factory()->create();

    $studentTwo = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $studentTwo,
        $staff
    );

    $response = $this->actingAs($staff)->get(
        route('students.documents.download', [
            'student' => $studentOne,
            'document' => $document,
        ])
    );

    $response->assertNotFound();
});

it('returns not found when a document file is missing', function () {
    $staff = makeStudentDocumentTestUser('staff');

    $student = Student::factory()->create();

    $document = $student->documents()->create([
        'uploaded_by' => $staff->getKey(),
        'title' => 'Missing Document',
        'category' => 'academic',
        'original_name' => 'missing-document.pdf',
        'file_path' => 'students/'.$student->getKey().'/missing.pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 100,
    ]);

    $response = $this->actingAs($staff)->get(
        route('students.documents.download', [
            'student' => $student,
            'document' => $document,
        ])
    );

    $response->assertNotFound();
});

it('allows administrators to delete student documents', function () {
    $admin = makeStudentDocumentTestUser('admin');

    $student = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $student,
        $admin
    );

    $path = $document->file_path;

    Storage::disk('student_documents')->assertExists($path);

    $response = $this->actingAs($admin)->delete(
        route('students.documents.destroy', [
            'student' => $student,
            'document' => $document,
        ])
    );

    $response->assertRedirect(
        route('students.documents.index', $student)
    );

    $response->assertSessionHas(
        'success',
        'Student document deleted successfully.'
    );

    $this->assertDatabaseMissing('student_documents', [
        'id' => $document->getKey(),
    ]);

    Storage::disk('student_documents')->assertMissing($path);

    $auditLog = AuditLog::query()
        ->where('event', 'student.document_deleted')
        ->where('auditable_type', $document->getMorphClass())
        ->where('auditable_id', $document->getKey())
        ->firstOrFail();

    expect($auditLog->user_id)->toBe($admin->getKey());

    expect($auditLog->properties['student_id'])
        ->toBe($student->getKey());
});

it('prevents staff from deleting student documents', function () {
    $admin = makeStudentDocumentTestUser('admin');

    $staff = makeStudentDocumentTestUser('staff');

    $student = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $student,
        $admin
    );

    $response = $this->actingAs($staff)->delete(
        route('students.documents.destroy', [
            'student' => $student,
            'document' => $document,
        ])
    );

    $response->assertForbidden();

    $this->assertDatabaseHas('student_documents', [
        'id' => $document->getKey(),
    ]);

    Storage::disk('student_documents')
        ->assertExists($document->file_path);
});

it('prevents deleting another students document', function () {
    $admin = makeStudentDocumentTestUser('admin');

    $studentOne = Student::factory()->create();

    $studentTwo = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $studentTwo,
        $admin
    );

    $response = $this->actingAs($admin)->delete(
        route('students.documents.destroy', [
            'student' => $studentOne,
            'document' => $document,
        ])
    );

    $response->assertNotFound();

    $this->assertDatabaseHas('student_documents', [
        'id' => $document->getKey(),
    ]);

    Storage::disk('student_documents')
        ->assertExists($document->file_path);
});

it('does not expose archived student documents through ordinary document routes', function (
    string $role
): void {
    $user = makeStudentDocumentTestUser($role);

    $student = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $student,
        $user
    );

    $student->delete();

    $this->actingAs($user)
        ->get(route('students.documents.index', $student))
        ->assertNotFound();

    $this->get(route('students.documents.download', [
        $student,
        $document,
    ]))->assertNotFound();

    $this->assertDatabaseHas('student_documents', [
        'id' => $document->id,
        'student_id' => $student->id,
    ]);

    Storage::disk('student_documents')
        ->assertExists($document->file_path);
})->with([
    'administrator' => ['admin'],
    'staff' => ['staff'],
]);

it('does not allow document deletion through an archived student route', function (): void {
    $administrator = makeStudentDocumentTestUser(
        User::ROLE_ADMIN
    );

    $student = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $student,
        $administrator
    );

    $student->delete();

    $originalAttributes = $document->fresh()->getRawOriginal();

    $this->actingAs($administrator)
        ->delete(route('students.documents.destroy', [
            $student,
            $document,
        ]))->assertNotFound();

    $persistedDocument = $document->fresh();

    expect($persistedDocument)->not->toBeNull();

    $currentAttributes = $persistedDocument->getRawOriginal();

    ksort($originalAttributes);
    ksort($currentAttributes);

    expect($currentAttributes)
        ->toBe($originalAttributes);

    Storage::disk('student_documents')
        ->assertExists($document->file_path);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'student.document_deleted',
        'auditable_id' => $document->id,
    ]);
});

it('rejects downloads of documents with unsupported stored extensions', function (
    string $extension
): void {
    $staff = makeStudentDocumentTestUser(User::ROLE_STAFF);

    $student = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $student,
        $staff
    );

    $disk = Storage::disk('student_documents');

    $originalPath = $document->file_path;

    $unexpectedPath = 'students/'.$student->getKey()
        .'/'.Str::uuid().'.'.$extension;

    $disk->put($unexpectedPath, 'Synthetic test content');

    $document->update([
        'file_path' => $unexpectedPath,
    ]);

    $this->actingAs($staff)
        ->get(route('students.documents.download', [
            $student,
            $document,
        ]))
        ->assertNotFound();

    $this->assertDatabaseHas('student_documents', [
        'id' => $document->id,
        'file_path' => $unexpectedPath,
    ]);

    $disk->assertExists($originalPath);
    $disk->assertExists($unexpectedPath);
})->with([
    'text extension' => ['txt'],
    'unsupported image extension' => ['gif'],
    'spreadsheet extension' => ['xlsx'],
]);

it('preserves document state when deleting a document with an unsupported stored extension', function (
    string $extension
): void {
    $admin = makeStudentDocumentTestUser(User::ROLE_ADMIN);

    $student = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $student,
        $admin
    );

    $disk = Storage::disk('student_documents');

    $originalPath = $document->file_path;

    $unexpectedPath = 'students/'.$student->getKey()
        .'/'.Str::uuid().'.'.$extension;

    $disk->put($unexpectedPath, 'Synthetic test content');

    $document->update([
        'file_path' => $unexpectedPath,
    ]);

    $originalAttributes = $document->fresh()
        ->getRawOriginal();

    $this->actingAs($admin)
        ->delete(route('students.documents.destroy', [
            $student,
            $document,
        ]))
        ->assertNotFound();

    $persistedDocument = $document->fresh();

    expect($persistedDocument)->not->toBeNull();

    $currentAttributes = $persistedDocument
        ->getRawOriginal();

    ksort($originalAttributes);
    ksort($currentAttributes);

    expect($currentAttributes)
        ->toBe($originalAttributes);

    $disk->assertExists($originalPath);
    $disk->assertExists($unexpectedPath);

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'student.document_deleted',
        'auditable_id' => $document->id,
    ]);
})->with([
    'text extension' => ['txt'],
    'unsupported image extension' => ['gif'],
    'spreadsheet extension' => ['xlsx'],
]);

// Test group A — Supported upload formats
it('stores supported document formats using canonical private filenames', function (
    string $originalName,
    string $mimeType,
    string $expectedExtension
): void {
    $staff = makeStudentDocumentTestUser(User::ROLE_STAFF);

    $student = Student::factory()->create();

    $file = UploadedFile::fake()->create(
        $originalName,
        100,
        $mimeType
    );

    $this->actingAs($staff)
        ->post(route('students.documents.store', $student), [
            'title' => 'Supported Document',
            'category' => 'academic',
            'file' => $file,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(
            route('students.documents.index', $student)
        );

    $document = $student->documents()->sole();

    expect($document->original_name)->toBe($originalName);

    expect($document->mime_type)->toBe($mimeType);

    expect(
        pathinfo($document->file_path, PATHINFO_EXTENSION)
    )->toBe($expectedExtension);

    expect(
        Str::isUuid(
            pathinfo($document->file_path, PATHINFO_FILENAME)
        )
    )->toBeTrue();

    expect(
        StudentDocumentPath::isValid(
            $student->getKey(),
            $document->file_path
        )
    )->toBeTrue();

    Storage::disk('student_documents')
        ->assertExists($document->file_path);
})->with([
    'PDF document' => [
        'transcript.pdf',
        'application/pdf',
        'pdf',
    ],
    'JPG document' => [
        'document.jpg',
        'image/jpeg',
        'jpg',
    ],
    'JPEG document' => [
        'document.jpeg',
        'image/jpeg',
        'jpg',
    ],
    'PNG document' => [
        'document.png',
        'image/png',
        'png',
    ],
    'uppercase PDF extension' => [
        'transcript.PDF',
        'application/pdf',
        'pdf',
    ],
]);

// Test group B — Original filename extension restrictions
it('rejects document uploads with unsupported original filename extensions', function (
    string $filename
): void {
    $staff = makeStudentDocumentTestUser(User::ROLE_STAFF);

    $student = Student::factory()->create();

    $file = UploadedFile::fake()->create(
        $filename,
        100,
        'application/pdf'
    );

    $this->actingAs($staff)
        ->post(route('students.documents.store', $student), [
            'title' => 'Document Validation Test',
            'category' => 'academic',
            'file' => $file,
        ])
        ->assertSessionHasErrors('file');

    expect(
        $student->documents()->count()
    )->toBe(0);

    expect(
        Storage::disk('student_documents')->allFiles()
    )->toBeEmpty();

    $this->assertDatabaseMissing('audit_logs', [
        'event' => 'student.document_uploaded',
    ]);

    $this->assertDatabaseCount('notifications', 0);
})->with([
    'unsupported text extension' => ['document.txt'],
    'unsupported spreadsheet extension' => ['document.xlsx'],
    'missing extension' => ['document'],
]);

// Test group C — Server-controlled metadata protection
it('preserves server controlled metadata during document uploads', function (): void {
    $staff = makeStudentDocumentTestUser(User::ROLE_STAFF);

    $otherUser = makeStudentDocumentTestUser(User::ROLE_ADMIN);

    $student = Student::factory()->create();

    $otherStudent = Student::factory()->create();

    $file = UploadedFile::fake()->create(
        'academic-record.pdf',
        100,
        'application/pdf'
    );

    $this->actingAs($staff)
        ->post(route('students.documents.store', $student), [
            'title' => 'Academic Record',
            'category' => 'academic',
            'description' => 'Document metadata test',
            'file' => $file,

            // These attributes must remain server controlled.
            'student_id' => $otherStudent->getKey(),
            'uploaded_by' => $otherUser->getKey(),
            'original_name' => 'different-name.pdf',
            'file_path' => 'unexpected.pdf',
            'mime_type' => 'text/plain',
            'file_size' => 1,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(
            route('students.documents.index', $student)
        );

    $document = $student->documents()->sole();

    expect($document->student_id)
        ->toBe($student->getKey());

    expect($document->uploaded_by)
        ->toBe($staff->getKey());

    expect($document->original_name)
        ->toBe('academic-record.pdf');

    expect($document->mime_type)
        ->toBe('application/pdf');

    expect((int) $document->file_size)
        ->toBe((int) $file->getSize());

    expect($document->file_path)
        ->not->toBe('unexpected.pdf');

    expect($otherStudent->documents()->count())
        ->toBe(0);

    expect(
        StudentDocumentPath::isValid(
            $student->getKey(),
            $document->file_path
        )
    )->toBeTrue();

    Storage::disk('student_documents')
        ->assertExists($document->file_path);

    Storage::disk('student_documents')
        ->assertMissing('unexpected.pdf');
});

// Test A — Rollback following audit logging failure
it('rolls back document uploads when audit logging fails', function (): void {
    $staff = makeStudentDocumentTestUser(User::ROLE_STAFF);

    $student = Student::factory()->create();

    $existingDocument = createStudentDocumentTestRecord(
        $student,
        $staff
    );

    $disk = Storage::disk('student_documents');

    $originalFiles = $disk->allFiles();

    $originalAuditCount = AuditLog::query()->count();

    $this->mock(AuditLogger::class, function ($mock): void {
        $mock->shouldReceive('record')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'Simulated document audit failure.'
                )
            );
    });

    $file = UploadedFile::fake()->create(
        'academic-record.pdf',
        100,
        'application/pdf'
    );

    $this->actingAs($staff)
        ->post(route('students.documents.store', $student), [
            'title' => 'Failed Document Upload',
            'category' => 'academic',
            'file' => $file,
        ])
        ->assertStatus(500);

    expect($student->documents()->count())->toBe(1);

    $this->assertDatabaseHas('student_documents', [
        'id' => $existingDocument->id,
        'file_path' => $existingDocument->file_path,
    ]);

    $this->assertDatabaseMissing('student_documents', [
        'student_id' => $student->id,
        'title' => 'Failed Document Upload',
    ]);

    expect(AuditLog::query()->count())
        ->toBe($originalAuditCount);

    expect($disk->allFiles())
        ->toEqualCanonicalizing($originalFiles);

    $disk->assertExists($existingDocument->file_path);

    $this->assertDatabaseCount('notifications', 0);
});

// Test B — Rollback following notification failure
it('rolls back document metadata and audit records when notification delivery fails', function (): void {
    $staff = makeStudentDocumentTestUser(User::ROLE_STAFF);

    makeStudentDocumentTestUser(User::ROLE_ADMIN);

    $student = Student::factory()->create();

    $existingDocument = createStudentDocumentTestRecord(
        $student,
        $staff
    );

    $disk = Storage::disk('student_documents');

    $originalFiles = $disk->allFiles();

    $originalAuditCount = AuditLog::query()->count();

    $this->mock(NotificationService::class, function ($mock): void {
        $mock->shouldReceive('notifyOtherActiveUsers')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'Simulated document notification failure.'
                )
            );
    });

    $file = UploadedFile::fake()->create(
        'academic-record.pdf',
        100,
        'application/pdf'
    );

    $this->actingAs($staff)
        ->post(route('students.documents.store', $student), [
            'title' => 'Failed Notification Upload',
            'category' => 'academic',
            'file' => $file,
        ])
        ->assertStatus(500);

    expect($student->documents()->count())->toBe(1);

    $this->assertDatabaseHas('student_documents', [
        'id' => $existingDocument->id,
        'file_path' => $existingDocument->file_path,
    ]);

    $this->assertDatabaseMissing('student_documents', [
        'student_id' => $student->id,
        'title' => 'Failed Notification Upload',
    ]);

    expect(AuditLog::query()->count())
        ->toBe($originalAuditCount);

    expect($disk->allFiles())
        ->toEqualCanonicalizing($originalFiles);

    $disk->assertExists($existingDocument->file_path);

    $this->assertDatabaseCount('notifications', 0);
});

// Step 2 — Download filename regression tests
it('uses sanitized attachment filenames for stored student documents', function (
    string $storedName,
    string $expectedName
): void {
    $staff = makeStudentDocumentTestUser(User::ROLE_STAFF);

    $student = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $student,
        $staff
    );

    $document->update([
        'original_name' => $storedName,
    ]);

    $originalPath = $document->file_path;

    $response = $this->actingAs($staff)
        ->get(route('students.documents.download', [
            $student,
            $document,
        ]));

    $response->assertOk();

    $response->assertDownload($expectedName);

    $response->assertHeader(
        'Content-Type',
        'application/octet-stream'
    );

    $response->assertHeader(
        'X-Content-Type-Options',
        'nosniff'
    );

    $this->assertDatabaseHas('student_documents', [
        'id' => $document->id,
        'original_name' => $storedName,
        'file_path' => $originalPath,
    ]);

    Storage::disk('student_documents')
        ->assertExists($originalPath);
})->with([
    'ordinary filename' => [
        'transcript.pdf',
        'transcript.pdf',
    ],
    'surrounding whitespace' => [
        '  transcript.pdf  ',
        'transcript.pdf',
    ],
    'empty stored filename' => [
        '',
        'document',
    ],
    'whitespace-only filename' => [
        '   ',
        'document',
    ],
    'single dot filename' => [
        '.',
        'document',
    ],
    'double dot filename' => [
        '..',
        'document',
    ],
    'filename containing spaces' => [
        'Student Academic Record.pdf',
        'Student Academic Record.pdf',
    ],
    'uppercase filename extension' => [
        'Transcript.PDF',
        'Transcript.PDF',
    ],
]);

// Task 27.5.61 — Multilingual download compatibility
it('preserves multilingual document attachment filenames', function (
    string $filename
): void {
    $staff = makeStudentDocumentTestUser(User::ROLE_STAFF);

    $student = Student::factory()->create();

    $document = createStudentDocumentTestRecord(
        $student,
        $staff
    );

    $document->update([
        'original_name' => $filename,
    ]);

    $response = $this->actingAs($staff)
        ->get(route('students.documents.download', [
            $student,
            $document,
        ]));

    $response->assertOk();

    $disposition = $response->headers->get(
        'Content-Disposition'
    );

    expect($disposition)->not->toBeNull();

    expect($disposition)
        ->toStartWith('attachment;');

    expect($disposition)
        ->toContain(
            "filename*=utf-8''".rawurlencode($filename)
        );

    $this->assertDatabaseHas('student_documents', [
        'id' => $document->id,
        'original_name' => $filename,
    ]);

    Storage::disk('student_documents')
        ->assertExists($document->file_path);
})->with([
    'Sinhala filename' => [
        'ශිෂ්‍ය වාර්තාව.pdf',
    ],
    'Tamil filename' => [
        'மாணவர் பதிவு.pdf',
    ],
]);
