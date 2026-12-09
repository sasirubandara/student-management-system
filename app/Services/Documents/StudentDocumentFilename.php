<?php

namespace App\Services\Documents;

class StudentDocumentFilename
{
    private const MAX_LENGTH = 255;

    private const DEFAULT_NAME = 'document';

    /**
     * Return a sanitized document display or download filename.
     */
    public static function sanitize(string $filename): string
    {
        $filename = basename(
            str_replace('\\', '/', $filename)
        );

        $filename = preg_replace(
            '/[\x00-\x1F\x7F]/',
            '',
            $filename
        ) ?? '';

        $filename = trim($filename);

        if (
            $filename === ''
            || $filename === '.'
            || $filename === '..'
        ) {
            return self::DEFAULT_NAME;
        }

        return mb_substr(
            $filename,
            0,
            self::MAX_LENGTH
        );
    }
}
