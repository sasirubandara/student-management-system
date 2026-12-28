<?php

namespace App\Jobs;

use App\Models\AttendanceSession;
use App\Models\Examination;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Services\PrivateStorageMutation;
use App\Services\PrivateStorageMutationException;
use App\Services\Reports\ReportExportContent;
use App\Services\Reports\ReportExportFileGenerator;
use App\Services\Reports\ReportExportPath;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class GenerateReportExport implements ShouldBeUnique, ShouldQueue
{
    use Queueable {
        __unserialize as private restoreQueuedProperties;
    }

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    // Allow recovery after a lost dispatch lock; outstanding queue rows still prevent duplicates.
    public int $uniqueFor = 600;

    public readonly string $processingToken;

    public function __construct(
        public readonly int $exportRequestId
    ) {
        $this->processingToken = (string) Str::uuid();

        $this->onQueue('report-exports');
    }

    public function __unserialize(array $values): void
    {
        $this->restoreQueuedProperties($values);

        // Older payloads (and direct queue pushes) have no recorded lock
        // owner. Never let such a job force-release a newer dispatch lock.
        if (! is_string($this->uniqueLockOwner) || $this->uniqueLockOwner === '') {
            $this->uniqueLockOwner = 'unowned-report-export';
        }
    }

    public function uniqueId(): string
    {
        return (string) $this->exportRequestId;
    }

    public function handle(ReportExportFileGenerator $generator): void
    {
        $mutation = app(PrivateStorageMutation::class);
        $mutation->assertConfiguration();

        $claimed = ReportExportRequest::query()
            ->whereKey($this->exportRequestId)
            ->where('status', ReportExportRequest::STATUS_PENDING)
            ->update([
                'status' => ReportExportRequest::STATUS_PROCESSING,
                'processing_token' => $this->processingToken,
                'started_at' => now(),
                'failure_message' => null,
            ]);

        if ($claimed !== 1) {
            return;
        }

        $export = ReportExportRequest::findOrFail(
            $this->exportRequestId
        );

        $requester = $export->requestedBy;

        if ($requester === null || ! $requester->isActive()) {
            throw new RuntimeException(
                'The export requester is unavailable or inactive.'
            );
        }

        $gate = Gate::forUser($requester);

        switch ($export->report_type) {
            case ReportExportRequest::REPORT_STUDENT:
                $studentId = $export->filters['student_id'] ?? null;

                if (! is_int($studentId)) {
                    throw new RuntimeException(
                        'The student export request is invalid.'
                    );
                }

                $student = Student::withTrashed()
                    ->findOrFail($studentId);

                if ($student->trashed()) {
                    $gate->authorize('viewArchived', Student::class);
                } else {
                    $gate->authorize('view', $student);
                }

                break;

            case ReportExportRequest::REPORT_ATTENDANCE:
                $gate->authorize(
                    'viewAny',
                    AttendanceSession::class
                );

                break;

            case ReportExportRequest::REPORT_EXAMINATION:
                $gate->authorize(
                    'viewAny',
                    Examination::class
                );

                break;

            default:
                throw new RuntimeException(
                    'Unsupported report type.'
                );
        }

        if (! in_array($export->format, [
            ReportExportRequest::FORMAT_PDF,
            ReportExportRequest::FORMAT_XLSX,
        ], true)) {
            throw new RuntimeException(
                'Unsupported report format.'
            );
        }

        $path = ReportExportPath::file(
            $export->uuid,
            $this->processingToken,
            $export->format
        );

        $destination = $mutation->capture('local', $path);

        if ($destination['file'] !== null) {
            throw new PrivateStorageMutationException;
        }

        $content = $generator->generate($export);

        $stillOwned = ReportExportRequest::query()
            ->whereKey($this->exportRequestId)
            ->where(
                'status',
                ReportExportRequest::STATUS_PROCESSING
            )
            ->where('processing_token', $this->processingToken)
            ->exists();

        if (! $stillOwned) {
            return;
        }

        ReportExportContent::assertValidSignature($content, $export->format);

        $exportId = $export->id;
        $warn = static fn () => self::warnCleanup('Report export cleanup failed after generation error.', $exportId);
        $snapshot = $mutation->put('local', $path, $content, $warn);

        $cleanup = static function () use ($mutation, $path, $snapshot, $warn): void {
            try {
                $mutation->remove('local', $path, $snapshot);
            } catch (Throwable) {
                $warn();
            }
        };

        try {
            // The completion status and audit entry must succeed together.
            DB::transaction(function () use (
                $export,
                $requester,
                $path
            ): void {
                $updated = ReportExportRequest::query()
                    ->whereKey($export->id)
                    ->where(
                        'status',
                        ReportExportRequest::STATUS_PROCESSING
                    )
                    ->where('processing_token', $this->processingToken)
                    ->update([
                        'status' => ReportExportRequest::STATUS_COMPLETED,
                        'storage_disk' => 'local',
                        'storage_path' => $path,
                        'completed_at' => now(),
                        'expires_at' => now()->addDay(),
                        'failure_message' => null,
                    ]);

                if ($updated !== 1) {
                    throw new RuntimeException(
                        'The export request could not be completed.'
                    );
                }

                app(AuditLogger::class)->record(
                    event: 'reports.export.generated',
                    auditable: $export,
                    properties: [
                        'report_type' => $export->report_type,
                        'format' => $export->format,
                    ],
                    actor: $requester
                );
            });
        } catch (Throwable $exception) {
            $cleanup();

            throw $exception;
        }

        // A successful nested completion can still be rolled back by its caller.
        if (DB::transactionLevel() > 0) {
            DB::afterRollBack($cleanup);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $export = ReportExportRequest::find($this->exportRequestId);

        if ($export === null) {
            return;
        }

        // Never modify an already-completed or expired export.
        if ($export->status !== ReportExportRequest::STATUS_PROCESSING) {
            return;
        }

        $updated = ReportExportRequest::query()
            ->whereKey($export->id)
            ->where('status', ReportExportRequest::STATUS_PROCESSING)
            ->where('processing_token', $this->processingToken)
            ->update([
                'status' => ReportExportRequest::STATUS_FAILED,
                'failure_message' => 'Report generation failed.',
                'storage_disk' => null,
                'storage_path' => null,
                'completed_at' => null,
                'expires_at' => null,
            ]);

        if ($updated !== 1) {
            return;
        }

        // Irreversible file cleanup must follow the failure-state commit.
        // Capture only the current attempt's validated physical identity.
        try {
            $path = ReportExportPath::file(
                $export->uuid,
                $this->processingToken,
                $export->format
            );
            $mutation = app(PrivateStorageMutation::class);
            $snapshot = $mutation->capture('local', $path);

            DB::afterCommit(function () use ($mutation, $path, $snapshot, $export): void {
                try {
                    $stillFailed = ReportExportRequest::query()
                        ->whereKey($export->id)
                        ->where('status', ReportExportRequest::STATUS_FAILED)
                        ->where('processing_token', $this->processingToken)
                        ->exists();

                    if ($stillFailed) {
                        $mutation->remove('local', $path, $snapshot);
                    }
                } catch (Throwable) {
                    self::warnCleanup('Failed to clean up a report export file.', $export->id);
                }
            });
        } catch (Throwable) {
            self::warnCleanup('Failed to clean up a report export file.', $export->id);
        }
    }

    private static function warnCleanup(string $message, int $exportId): void
    {
        rescue(static fn () => Log::warning($message, [
            'report_export_request_id' => $exportId,
        ]), report: false);
    }
}
