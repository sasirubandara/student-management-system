<?php

use App\Contracts\ReportPdfRenderer;
use App\Services\Reports\ChromeReportPdfRenderer;

it('implements the report renderer contract', function (): void {
    expect(new ChromeReportPdfRenderer)
        ->toBeInstanceOf(ReportPdfRenderer::class);
});

it('rejects unsupported page orientations', function (): void {
    $renderer = new ChromeReportPdfRenderer;

    expect(fn () => $renderer->render(
        'reports.exports.student-pdf',
        [],
        'diagonal'
    ))->toThrow(InvalidArgumentException::class);
});
