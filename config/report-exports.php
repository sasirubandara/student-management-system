<?php

return [
    /*
     * PDF engine used by the asynchronous report exporter.
     *
     * Supported values: dompdf, chrome
     *
     * Existing synchronous PDF routes are unaffected.
     */
    'pdf_renderer' => env(
        'REPORT_EXPORT_PDF_RENDERER',
        'dompdf'
    ),
];
