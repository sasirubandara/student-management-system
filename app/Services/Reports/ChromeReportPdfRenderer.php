<?php

namespace App\Services\Reports;

use App\Contracts\ReportPdfRenderer;
use InvalidArgumentException;
use RuntimeException;
use Spatie\LaravelPdf\Facades\Pdf;

class ChromeReportPdfRenderer implements ReportPdfRenderer
{
    public function render(
        string $view,
        array $data,
        string $orientation = 'portrait'
    ): string {
        if (! in_array($orientation, [
            'portrait',
            'landscape',
        ], true)) {
            throw new InvalidArgumentException(
                'Unsupported PDF orientation.'
            );
        }

        $builder = Pdf::view($view, $data)
            ->driver('chrome')
            ->format('a4');

        if ($orientation === 'landscape') {
            $builder->landscape();
        }

        $content = $builder->generatePdfContent();

        if (! str_starts_with($content, '%PDF-')) {
            throw new RuntimeException(
                'The Chrome renderer returned an invalid PDF.'
            );
        }

        return $content;
    }
}
