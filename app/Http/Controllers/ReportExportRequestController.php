<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateReportExport;
use App\Models\ReportExportRequest;
use App\Services\AuditLogger;
use App\Services\Reports\ReportExportAccess;
use App\Services\Reports\ReportExportRequestCreator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
        $export = DB::transaction(function () use (
            $request,
            $creator,
            $auditLogger
        ) {
            $export = $creator->create(
                $request->user(),
                $request->all()
            );

            $auditLogger->record(
                event: 'reports.export.requested',
                auditable: $export,
                properties: [
                    'report_type' => $export->report_type,
                    'format' => $export->format,
                ],
                actor: $request->user()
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
        $export = $access->findAuthorized(
            $request->user(),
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
            in_array($export->format, [
                ReportExportRequest::FORMAT_PDF,
                ReportExportRequest::FORMAT_XLSX,
            ], true),
            404
        );

        abort_unless(
            is_string($export->processing_token)
                && preg_match(
                    '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i',
                    $export->processing_token
                ) === 1,
            404
        );

        $expectedPath = 'report-exports/'
            .$export->uuid
            .'/'
            .$export->processing_token
            .'/report.'
            .$export->format;

        // Never use an arbitrary disk or file path from an export record.
        abort_unless(
            $export->storage_disk === 'local'
                && $export->storage_path === $expectedPath,
            404
        );

        $disk = Storage::disk('local');

        abort_unless($disk->exists($expectedPath), 404);

        $contentType = $export->format === ReportExportRequest::FORMAT_PDF
            ? 'application/pdf'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        $filename = 'academic-'
            .$export->report_type
            .'-report.'
            .$export->format;

        $response = $disk->download(
            $expectedPath,
            $filename,
            [
                'Content-Type' => $contentType,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );

        // Records download initiation, not confirmed transfer completion.
        $auditLogger->record(
            event: 'reports.export.downloaded',
            auditable: $export,
            properties: [
                'report_type' => $export->report_type,
                'format' => $export->format,
            ],
            actor: $request->user()
        );

        return $response;
    }
}
