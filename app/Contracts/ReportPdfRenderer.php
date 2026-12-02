<?php

namespace App\Contracts;

interface ReportPdfRenderer
{
    /**
     * Render an academic report Blade view as PDF bytes.
     *
     * @param  array<string, mixed>  $data
     */
    public function render(
        string $view,
        array $data,
        string $orientation = 'portrait'
    ): string;
}
