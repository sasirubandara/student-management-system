<?php

namespace App\Services\Reports;

use App\Models\ReportExportRequest;
use RuntimeException;

final class ReportExportContent
{
    public static function mimeType(string $format): string
    {
        return match ($format) {
            ReportExportRequest::FORMAT_PDF => 'application/pdf',
            ReportExportRequest::FORMAT_XLSX => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => throw new RuntimeException('Unsupported report format.'),
        };
    }

    public static function assertValidSignature(string $content, string $format): void
    {
        if (! self::hasValidSignature($content, $format)) {
            throw new RuntimeException('The generated report has an invalid file signature.');
        }
    }

    /**
     * Inspect only the prefix and leave the same private stream ready for delivery.
     *
     * @param  resource  $stream
     */
    public static function validateStream($stream, string $format): bool
    {
        $prefix = fread($stream, 6);

        return $prefix !== false
            && self::hasValidSignature($prefix, $format)
            && rewind($stream);
    }

    private static function hasValidSignature(string $content, string $format): bool
    {
        $signature = match ($format) {
            ReportExportRequest::FORMAT_PDF => '%PDF-',
            ReportExportRequest::FORMAT_XLSX => "PK\x03\x04",
            default => null,
        };

        return $signature !== null
            && strlen($content) > strlen($signature)
            && str_starts_with($content, $signature);
    }
}
