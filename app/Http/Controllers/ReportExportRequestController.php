<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;
use App\Services\AuditLogger;
use App\Services\Reports\ReportExportAccess;
use App\Services\Reports\ReportExportContent;
use App\Services\Reports\ReportExportPath;
use App\Services\Reports\ReportExportRequestCreator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ReportExportRequestController extends Controller
{
    /**
- Create, audit, and queue an authorized report export.
     */
    public function store(
        Request $request,
        ReportExportRequestCreator $creator,
        AuditLogger $auditLogger
    ): JsonResponse|RedirectResponse {
        $actor = $request->user();

        $export = DB::transaction(function () use (
            $request,
            $creator,
            $auditLogger,
            $actor
        ) {
            $export = $creator->create(
                $actor,
                $request->all()
            );

            $auditLogger->record(
                event: 'reports.export.requested',
                auditable: $export,
                properties: [
                    'report_type' => $export->report_type,
                    'format' => $export->format,
                ],
                actor: $actor
            );

            GenerateReportExport::dispatch($export->id)
                ->afterCommit();

            return $export;
        });

        if (! $request->expectsJson()) {
            return redirect()
                ->route('reports.exports.index')
                ->with(
                    'success',
                    'Your report export has been queued successfully.'
                );
        }

        return response()->json([
            'message' => 'Report export queued successfully.',
            'data' => [
                'uuid' => $export->uuid,
                'report_type' => $export->report_type,
                'format' => $export->format,
                'status' => $export->status,
                'created_at' => $export->created_at->toIso8601String(),
            ],
        ], 201);
    }

    /**
- Display the status of an authorized export request.
     */
    public function show(
        Request $request,
        string $exportUuid,
        ReportExportAccess $access
    ): JsonResponse {
        $export = $access->findAuthorized(
            $request->user(),
            $exportUuid
        );

        return response()->json([
            'data' => [
                'uuid' => $export->uuid,
                'report_type' => $export->report_type,
                'format' => $export->format,
                'status' => $export->status,
                'created_at' => $export->created_at?->toIso8601String(),
                'started_at' => $export->started_at?->toIso8601String(),
                'completed_at' => $export->completed_at?->toIso8601String(),
                'expires_at' => $export->expires_at?->toIso8601String(),
            ],
        ], 200, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
- Download a completed export from private storage.
     */
    public function download(
        Request $request,
        string $exportUuid,
        ReportExportAccess $access,
        AuditLogger $auditLogger
    ): StreamedResponse {
        $actor = $request->user();

        $export = $access->findAuthorized(
            $actor,
            $exportUuid
        );

        abort_unless(
            $export->status === ReportExportRequest::STATUS_COMPLETED,
            409,
            'The report is not ready for download.'
        );

        abort_if(
            $export->expires_at === null
                || $export->expires_at->isPast(),
            410,
            'The report has expired.'
        );

        abort_unless(
            is_string($export->processing_token),
            404
        );

        try {
            $expectedPath = ReportExportPath::file(
                $export->uuid,
                $export->processing_token,
                $export->format
            );
        } catch (InvalidArgumentException) {
            abort(404);
        }

        // Never use an arbitrary disk or file path from an export record.
        abort_unless(
            $export->storage_disk === 'local'
                && $export->storage_path === $expectedPath,
            404
        );

        $disk = Storage::disk('local');

        abort_unless($disk->exists($expectedPath), 404);

        $stream = $disk->readStream($expectedPath);
        abort_unless(is_resource($stream), 404);

        try {
            abort_unless(ReportExportContent::validateStream($stream, $export->format), 404);

            $metadata = fstat($stream);
            abort_unless(isset($metadata['size']), 404);

            $filename = 'academic-'.$export->report_type.'-report.'.$export->format;
            $response = response()->streamDownload(
                static function () use ($stream): void {
                    try {
                        fpassthru($stream);
                    } finally {
                        fclose($stream);
                    }
                },
                $filename,
                [
                    'Content-Type' => ReportExportContent::mimeType($export->format),
                    'Content-Length' => (string) $metadata['size'],
                    'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ]
            );

            // Record initiation before releasing the stream to the client.
            DB::transaction(function () use ($auditLogger, $export, $actor): void {
                $auditLogger->record(
                    event: 'reports.export.downloaded',
                    auditable: $export,
                    properties: [
                        'report_type' => $export->report_type,
                        'format' => $export->format,
                    ],
                    actor: $actor
                );
            });

            return $response;
        } catch (Throwable $exception) {
            fclose($stream);

            throw $exception;
        }
    }
}
