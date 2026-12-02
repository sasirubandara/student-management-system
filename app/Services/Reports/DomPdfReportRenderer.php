<?php

namespace App\Services\Reports;

use App\Contracts\ReportPdfRenderer;
use Barryvdh\DomPDF\Facade\Pdf;
use InvalidArgumentException;

class DomPdfReportRenderer implements ReportPdfRenderer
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

        return Pdf::loadView($view, $data)
            ->setPaper('a4', $orientation)
            ->output();
    }
}
