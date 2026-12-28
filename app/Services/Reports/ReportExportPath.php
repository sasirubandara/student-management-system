<?php

namespace App\Services\Reports;

use App\Models\ReportExportRequest;
use InvalidArgumentException;

class ReportExportPath
{
    private const ROOT_DIRECTORY = 'report-exports';

    private const UUID_PATTERN =
        '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i';

    /**
     * Construct the private directory for an export request.
     */
    public static function directory(string $uuid): string
    {
        if (! self::isValidIdentifier($uuid)) {
            throw new InvalidArgumentException(
                'Invalid report export identifier.'
            );
        }

        return self::ROOT_DIRECTORY.'/'.$uuid;
    }

    /**
     * Construct the private file path for a generation attempt.
     */
    public static function file(
        string $uuid,
        string $processingToken,
        string $format
    ): string {
        $directory = self::directory($uuid);

        if (! self::isValidIdentifier($processingToken)) {
            throw new InvalidArgumentException(
                'Invalid report export processing token.'
            );
        }

        if (! in_array($format, [
            ReportExportRequest::FORMAT_PDF,
            ReportExportRequest::FORMAT_XLSX,
        ], true)) {
            throw new InvalidArgumentException(
                'Unsupported report export format.'
            );
        }

        return $directory
            .'/'.$processingToken
            .'/report.'.$format;
    }

    /**
     * Determine whether an identifier has the expected UUID structure.
     */
    public static function isValidIdentifier(string $value): bool
    {
        return preg_match(
            self::UUID_PATTERN,
            $value
        ) === 1;
    }

    /**
     * Recognize only the application's report file names for this export.
     */
    public static function isFileInDirectory(string $directory, string $path): bool
    {
        $segments = explode('/', $path);

        if (count($segments) !== 4 || implode('/', array_slice($segments, 0, 2)) !== $directory) {
            return false;
        }

        [, $uuid, $token, $filename] = $segments;
        $format = match ($filename) {
            'report.pdf' => ReportExportRequest::FORMAT_PDF,
            'report.xlsx' => ReportExportRequest::FORMAT_XLSX,
            default => null,
        };

        if ($format === null) {
            return false;
        }

        try {
            return self::file($uuid, $token, $format) === $path;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
