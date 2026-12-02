<?php

namespace App\Services\Reports;

use App\Contracts\ReportPdfRenderer;
use InvalidArgumentException;

class ReportPdfRendererResolver
{
    public function __construct(
        private readonly DomPdfReportRenderer $domPdf,
        private readonly ChromeReportPdfRenderer $chrome
    ) {}

    public function resolve(): ReportPdfRenderer
    {
        $driver = config('report-exports.pdf_renderer', 'dompdf');

        return match ($driver) {
            'dompdf' => $this->domPdf,
            'chrome' => $this->chrome,
            default => throw new InvalidArgumentException(
                'Unsupported report PDF renderer configuration.'
            ),
        };
    }
}
