<?php

declare(strict_types=1);

namespace Tests\Integration\Fixtures;

use App\Models\ReportExportRequest;
use Illuminate\Support\Facades\Storage;
use Throwable;

class TimeoutReportExportJob extends BlockingReportExportJob
{
    public int $timeout = 3;

    public bool $failOnTimeout = true;

    public function failed(?Throwable $exception): void
    {
        $export = ReportExportRequest::query()
            ->whereKey($this->exportId)
            ->where(
                'status',
                ReportExportRequest::STATUS_PROCESSING
            )
            ->where(
                'processing_token',
                $this->processingToken
            )
            ->first();

        if ($export === null) {
            return;
        }

        $updated = ReportExportRequest::query()
            ->whereKey($export->id)
            ->where(
                'status',
                ReportExportRequest::STATUS_PROCESSING
            )
            ->where(
                'processing_token',
                $this->processingToken
            )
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

        $path = 'report-exports/'
            .$export->uuid
            .'/'
            .$this->processingToken
            .'/report.pdf';

        Storage::disk('local')->delete($path);
    }
}
