<?php

namespace App\Services\Documents;

class StudentDocumentPath
{
    /**
     * File extensions supported by the student document storage system.
     */
    private const ALLOWED_EXTENSIONS = [
        'pdf',
        'jpg',
        'jpeg',
        'png',
    ];

    /**
     * Determine whether a stored document path belongs to the student
     * and conforms to the supported document storage structure.
     */
    public static function isValid(
        int $studentId,
        string $path
    ): bool {
        if ($studentId <= 0) {
            return false;
        }

        $segments = explode('/', $path);

        if (count($segments) !== 3) {
            return false;
        }

        [$directory, $ownerId, $filename] = $segments;

        if (
            $directory !== 'students'
            || $ownerId !== (string) $studentId
        ) {
            return false;
        }

        if (
            preg_match(
                '/\A[a-zA-Z0-9][a-zA-Z0-9_-]*\.[a-zA-Z0-9]+\z/',
                $filename
            ) !== 1
        ) {
            return false;
        }

        $extension = pathinfo(
            $filename,
            PATHINFO_EXTENSION
        );

        return in_array(
            $extension,
            self::ALLOWED_EXTENSIONS,
            true
        );
    }
}
