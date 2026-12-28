<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Documents\StudentDocumentFilename;
use App\Services\Documents\StudentDocumentPath;
use App\Services\NotificationService;
use App\Services\PrivateFileAccess;
use App\Services\PrivateStorageMutation;
use App\Services\PrivateStorageMutationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class StudentDocumentController extends Controller
{
    /**
     * Display the documents belonging to a student.
     */
    public function index(Student $student)
    {
        Gate::authorize('view', $student);

        $documents = $student->documents()
            ->with('uploadedBy')
            ->latest()
            ->paginate(15);

        return view('students.documents.index', compact(
            'student',
            'documents'
        ));
    }

    /**
     * Download a document belonging to a student.
     */
    public function download(
        Student $student,
        StudentDocument $document
    ) {
        Gate::authorize('view', $student);

        // Ensure this document belongs to the requested student.
        $document = $student->documents()
            ->whereKey($document->getKey())
            ->firstOrFail();

        // Validate the stored path before accessing the private filesystem.
        abort_unless(
            StudentDocumentPath::isValid(
                $student->getKey(),
                $document->file_path
            ),
            404
        );

        $stream = app(PrivateFileAccess::class)->open('student_documents', $document->file_path);

        // Force download instead of displaying the file in the browser.
        try {
            return response()->streamDownload(
                static fn () => PrivateFileAccess::send($stream),
                StudentDocumentFilename::sanitize(
                    $document->original_name
                ),
                [
                    'Content-Type' => 'application/octet-stream',
                    'Content-Length' => (string) fstat($stream)['size'],
                    'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ]
            );
        } catch (Throwable $exception) {
            PrivateFileAccess::close($stream);

            throw $exception;
        }
    }

    /**
     * Delete a student document.
     *
     * Only administrators authorized to delete student records
     * may delete student documents.
     */
    public function destroy(
        Request $request,
        Student $student,
        StudentDocument $document,
        AuditLogger $auditLogger
    ) {
        // The existing StudentPolicy restricts this ability to administrators.
        Gate::authorize('delete', $student);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $documentId = $document->getKey();

        // Delete the database record and create its audit entry together.
        [$filePath, $snapshot] = DB::transaction(function () use (
            $actor,
            $student,
            $documentId,
            $auditLogger
        ) {
            $scopedDocument = $student->documents()
                ->whereKey($documentId)
                ->lockForUpdate()
                ->firstOrFail();

            // Validate the stored path before deleting document metadata.
            abort_unless(
                StudentDocumentPath::isValid(
                    $student->getKey(),
                    $scopedDocument->file_path
                ),
                404
            );

            $path = $scopedDocument->file_path;

            try {
                $snapshot = app(PrivateStorageMutation::class)->capture('student_documents', $path);
            } catch (PrivateStorageMutationException $exception) {
                $this->storageUnavailable($exception);
            }

            // Preserve only non-sensitive metadata for the audit record.
            $auditProperties = [
                'student_id' => $student->getKey(),
                'category' => $scopedDocument->category,
                'mime_type' => $scopedDocument->mime_type,
                'file_size' => $scopedDocument->file_size,
                'changed_fields' => ['deleted'],
            ];

            if (! $scopedDocument->delete()) {
                throw new RuntimeException('Student document deletion was cancelled.');
            }

            $auditLogger->record(
                'student.document_deleted',
                $scopedDocument,
                $auditProperties,
                actor: $actor
            );

            return [$path, $snapshot];
        });

        // A surrounding transaction may still restore the document on rollback.
        $studentId = $student->getKey();
        $cleanupFailed = false;

        DB::afterCommit(function () use ($filePath, $snapshot, $studentId, $documentId, &$cleanupFailed): void {
            $cleanupFailed = ! $this->removePrivateFile($filePath, $snapshot, $studentId, $documentId);
        });

        // Only an immediately executed callback can change this response.
        if ($cleanupFailed) {
            return redirect()
                ->route('students.documents.index', $student)
                ->with(
                    'warning',
                    'The document record was deleted, but its stored file could not be removed. Please contact an administrator.'
                );
        }

        return redirect()
            ->route('students.documents.index', $student)
            ->with('success', 'Student document deleted successfully.');
    }

    /**
     * Store a document belonging to a student.
     */
    public function store(
        Request $request,
        Student $student,
        AuditLogger $auditLogger,
        NotificationService $notificationService
    ) {
        // The user must be authorized to view this student.
        Gate::authorize('view', $student);

        // The user must also have permission to create student records.
        Gate::authorize('create', Student::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $validated = $request->validate([
            'title' => [
                'required',
                'string',
                'max:150',
            ],

            'category' => [
                'required',
                'string',
                'in:academic,identification,consent,other',
            ],

            'description' => [
                'nullable',
                'string',
                'max:2000',
            ],

            'file' => [
                'required',
                'file',
                'extensions:pdf,jpg,jpeg,png',
                'mimes:pdf,jpg,jpeg,png',
                'mimetypes:application/pdf,image/jpeg,image/png',
                'max:5120',
            ],
        ]);

        /** @var UploadedFile $file */
        $file = $validated['file'];

        // Determine the file extension from its detected MIME type.
        $mimeType = $file->getMimeType();

        $extension = match ($mimeType) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',

            default => throw ValidationException::withMessages([
                'file' => 'The uploaded document must be a PDF, JPG, JPEG, or PNG file.',
            ]),
        };

        // Generate a unique filename rather than trusting the original name.
        $filename = Str::uuid()->toString().'.'.$extension;

        // Keep each student's documents in a separate directory.
        $directory = 'students/'.$student->getKey();

        // Storage may leave partial bytes even when it never returns a path.
        $storedPath = $directory.'/'.$filename;
        $studentId = $student->getKey();
        $rollbackRegistered = false;

        try {
            $snapshot = app(PrivateStorageMutation::class)->upload(
                'student_documents',
                $storedPath,
                $file,
                fn () => $this->warnPrivateFileCleanup($studentId),
            );
        } catch (PrivateStorageMutationException $exception) {
            $this->storageUnavailable($exception);
        }

        try {
            // Save document metadata and its audit entry together.
            DB::transaction(function () use (
                $student,
                $actor,
                $validated,
                $file,
                $storedPath,
                $snapshot,
                $mimeType,
                $auditLogger,
                $notificationService,
                $studentId,
                &$rollbackRegistered
            ): void {
                DB::afterRollBack(function () use ($storedPath, $snapshot, $studentId): void {
                    $this->removePrivateFile($storedPath, $snapshot, $studentId);
                });
                $rollbackRegistered = true;

                $document = $student->documents()->create([
                    'uploaded_by' => $actor->getKey(),

                    'title' => $validated['title'],

                    'category' => $validated['category'],

                    'original_name' => StudentDocumentFilename::sanitize(
                        $file->getClientOriginalName()
                    ),

                    'file_path' => $storedPath,

                    'mime_type' => $mimeType,

                    'file_size' => $file->getSize(),

                    'description' => $validated['description'] ?? null,
                ]);

                if (! $document->wasRecentlyCreated || ! $document->exists || $document->getKey() === null) {
                    throw new RuntimeException('Student document creation was not persisted.');
                }

                $auditLogger->record(
                    'student.document_uploaded',
                    $document,
                    [
                        'student_id' => $student->getKey(),
                        'category' => $document->category,
                        'mime_type' => $document->mime_type,
                        'file_size' => $document->file_size,
                    ],
                    actor: $actor
                );

                // Notify other active users about the document upload.
                $notificationService->notifyOtherActiveUsers(
                    actor: $actor,
                    event: 'student.document_uploaded',
                    title: 'Student document uploaded',
                    message: 'A new '
                        .$document->category
                        .' document titled "'
                        .$document->title
                        .'" was uploaded for '
                        .$student->first_name
                        .' '
                        .$student->last_name
                        .'.',
                    url: route('students.documents.index', $student),
                    icon: 'file-up',
                    recipientRoles: [
                        User::ROLE_ADMIN,
                        User::ROLE_STAFF,
                    ],
                );
            });
        } catch (Throwable $exception) {
            // Before the transaction takes ownership, handle transaction startup failures here.
            if (! $rollbackRegistered) {
                $this->removePrivateFile($storedPath, $snapshot, $studentId);
            }

            throw $exception;
        }

        return redirect()
            ->route('students.documents.index', $student)
            ->with('success', 'Student document uploaded successfully.');
    }

    private function storageUnavailable(PrivateStorageMutationException $exception): never
    {
        if (config('app.env') === 'production') {
            abort(503, $exception->getMessage());
        }

        throw $exception;
    }

    private function removePrivateFile(string $path, array $snapshot, int $studentId, ?int $documentId = null): bool
    {
        try {
            app(PrivateStorageMutation::class)->remove('student_documents', $path, $snapshot);

            return true;
        } catch (Throwable) {
            $this->warnPrivateFileCleanup($studentId, $documentId);

            return false;
        }
    }

    private function warnPrivateFileCleanup(int $studentId, ?int $documentId = null): void
    {
        $context = ['student_id' => $studentId];
        $message = 'Student document upload cleanup failed.';

        if ($documentId !== null) {
            $context['student_document_id'] = $documentId;
            $message = 'Student document file cleanup failed.';
        }

        // A logging outage must not mask the original failure or interrupt other transaction callbacks.
        rescue(static fn () => Log::warning($message, $context), report: false);
    }
}
