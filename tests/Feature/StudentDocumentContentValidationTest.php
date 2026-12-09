<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\User;
use App\Services\Documents\StudentDocumentPath;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Storage::fake('student_documents');
});

/**
 * Generate harmless document content using existing dependencies.
 */
function generateStudentDocumentTestContent(
    string $format
): string {
    if ($format === 'pdf') {
        return Pdf::loadHTML(
            '<html><body><p>Synthetic academic document.</p></body></html>'
        )->output();
    }

    $image = imagecreatetruecolor(16, 16);

    if ($image === false) {
        throw new RuntimeException(
            'Unable to create the synthetic test image.'
        );
    }

    ob_start();

    try {
        $generated = match ($format) {
            'jpg' => imagejpeg($image),
            'png' => imagepng($image),

            default => throw new InvalidArgumentException(
                'Unsupported synthetic fixture format.'
            ),
        };

        $content = ob_get_contents();

        if (! $generated || ! is_string($content) || $content === '') {
            throw new RuntimeException(
                'Unable to generate synthetic document content.'
            );
        }

        return $content;
    } finally {
        ob_end_clean();
    }
}

/**
 * Create a real temporary uploaded file without simulated MIME metadata.
 */
function createRealStudentDocumentTestUpload(
    string $path,
    string $filename,
    string $content
): UploadedFile {
    if (file_put_contents($path, $content) === false) {
        throw new RuntimeException(
            'Unable to write the synthetic upload fixture.'
        );
    }

    return new UploadedFile(
        $path,
        $filename,
        null,
        UPLOAD_ERR_OK,
        true
    );
}

it('accepts supported real document content and preserves stored bytes', function (
    string $format,
    string $mimeType
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();

    $content = generateStudentDocumentTestContent(
        $format
    );

    $temporaryPath = tempnam(
        sys_get_temp_dir(),
        'sms-document-'
    );

    expect($temporaryPath)->not->toBeFalse();

    try {
        $file = createRealStudentDocumentTestUpload(
            $temporaryPath,
            'synthetic-document.'.$format,
            $content
        );

        expect($file->getMimeType())->toBe($mimeType);

        $this->actingAs($staff)
            ->post(route('students.documents.store', $student), [
                'title' => 'Synthetic Document',
                'category' => 'academic',
                'file' => $file,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(
                route('students.documents.index', $student)
            );

        $document = $student->documents()->sole();

        expect($document->mime_type)
            ->toBe($mimeType);

        expect((int) $document->file_size)
            ->toBe(strlen($content));

        expect($document->uploaded_by)
            ->toBe($staff->getKey());

        expect(
            pathinfo(
                $document->file_path,
                PATHINFO_EXTENSION
            )
        )->toBe($format);

        expect(
            Str::isUuid(
                pathinfo(
                    $document->file_path,
                    PATHINFO_FILENAME
                )
            )
        )->toBeTrue();

        expect(
            StudentDocumentPath::isValid(
                $student->getKey(),
                $document->file_path
            )
        )->toBeTrue();

        $disk = Storage::disk('student_documents');

        $disk->assertExists($document->file_path);

        expect(
            $disk->get($document->file_path)
        )->toBe($content);

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'student.document_uploaded',
            'auditable_id' => $document->getKey(),
        ]);
    } finally {
        if (is_file($temporaryPath)) {
            unlink($temporaryPath);
        }
    }
})->with([
    'real PDF document' => [
        'pdf',
        'application/pdf',
    ],
    'real JPEG image' => [
        'jpg',
        'image/jpeg',
    ],
    'real PNG image' => [
        'png',
        'image/png',
    ],
]);

it('rejects unsupported real document content without persisting state', function (
    string $filename,
    string $content
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $student = Student::factory()->create();

    $originalAuditCount = AuditLog::query()->count();

    $temporaryPath = tempnam(
        sys_get_temp_dir(),
        'sms-invalid-document-'
    );

    expect($temporaryPath)->not->toBeFalse();

    try {
        $file = createRealStudentDocumentTestUpload(
            $temporaryPath,
            $filename,
            $content
        );

        $this->actingAs($staff)
            ->post(route('students.documents.store', $student), [
                'title' => 'Unsupported Document',
                'category' => 'academic',
                'file' => $file,
            ])
            ->assertSessionHasErrors('file');

        expect($student->documents()->count())
            ->toBe(0);

        expect(
            Storage::disk('student_documents')->allFiles()
        )->toBeEmpty();

        expect(AuditLog::query()->count())
            ->toBe($originalAuditCount);

        $this->assertDatabaseCount('notifications', 0);
    } finally {
        if (is_file($temporaryPath)) {
            unlink($temporaryPath);
        }
    }
})->with([
    'unsupported plain text document' => [
        'document.txt',
        'Synthetic plain text document.',
    ],
    'empty PDF document' => [
        'document.pdf',
        '',
    ],
    'empty JPEG document' => [
        'document.jpg',
        '',
    ],
    'empty PNG document' => [
        'document.png',
        '',
    ],
]);
