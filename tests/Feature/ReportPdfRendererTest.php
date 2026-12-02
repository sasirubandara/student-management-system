<?php

use App\Contracts\ReportPdfRenderer;
use App\Services\Reports\DomPdfReportRenderer;
use Barryvdh\DomPDF\Facade\Pdf;

it('implements the report PDF renderer contract', function (): void {
    expect(new DomPdfReportRenderer)
        ->toBeInstanceOf(ReportPdfRenderer::class);
});

it('renders a PDF using A4 portrait orientation', function (): void {
    $pdf = Mockery::mock(Barryvdh\DomPDF\PDF::class);

    $pdf->shouldReceive('setPaper')
        ->once()
        ->with('a4', 'portrait')
        ->andReturnSelf();

    $pdf->shouldReceive('output')
        ->once()
        ->andReturn('%PDF-1.4 test content');

    Pdf::shouldReceive('loadView')
        ->once()
        ->with(
            'reports.exports.student-pdf',
            ['example' => 'value']
        )
        ->andReturn($pdf);

    $content = (new DomPdfReportRenderer)->render(
        'reports.exports.student-pdf',
        ['example' => 'value']
    );

    expect($content)->toBe('%PDF-1.4 test content');
});

it('rejects unsupported PDF orientations', function (): void {
    expect(fn () => (new DomPdfReportRenderer)->render(
        'reports.exports.student-pdf',
        [],
        'diagonal'
    ))->toThrow(InvalidArgumentException::class);
});
