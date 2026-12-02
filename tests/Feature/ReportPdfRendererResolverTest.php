<?php

use App\Contracts\ReportPdfRenderer;
use App\Services\Reports\ChromeReportPdfRenderer;
use App\Services\Reports\DomPdfReportRenderer;
use App\Services\Reports\ReportPdfRendererResolver;
use InvalidArgumentException;

it('uses DomPDF when configured as the renderer', function (): void {
    config()->set('report-exports.pdf_renderer', 'dompdf');

    $renderer = app(ReportPdfRendererResolver::class)
        ->resolve();

    expect($renderer)
        ->toBeInstanceOf(ReportPdfRenderer::class)
        ->toBeInstanceOf(DomPdfReportRenderer::class);
});

it('selects Chromium when configured as the renderer', function (): void {
    config()->set('report-exports.pdf_renderer', 'chrome');

    $renderer = app(ReportPdfRendererResolver::class)
        ->resolve();

    expect($renderer)
        ->toBeInstanceOf(ReportPdfRenderer::class)
        ->toBeInstanceOf(ChromeReportPdfRenderer::class);
});

it('rejects an unsupported renderer configuration', function (): void {
    config()->set('report-exports.pdf_renderer', 'unknown');

    expect(fn () => app(ReportPdfRendererResolver::class)
        ->resolve()
    )->toThrow(InvalidArgumentException::class);
});

it('defaults to DomPDF when the configuration value is absent', function (): void {
    $configuration = config('report-exports');

    unset($configuration['pdf_renderer']);

    config()->set('report-exports', $configuration);

    expect(app(ReportPdfRendererResolver::class)->resolve())
        ->toBeInstanceOf(DomPdfReportRenderer::class);
});
