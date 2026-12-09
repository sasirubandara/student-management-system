<?php

use App\Services\Documents\StudentDocumentPath;

it('accepts supported student document storage paths', function (
    int $studentId,
    string $path
): void {
    expect(
        StudentDocumentPath::isValid($studentId, $path)
    )->toBeTrue();
})->with([
    'generated PDF filename' => [
        1,
        'students/1/550e8400-e29b-41d4-a716-446655440000.pdf',
    ],
    'generated JPG filename' => [
        1,
        'students/1/550e8400-e29b-41d4-a716-446655440000.jpg',
    ],
    'generated JPEG filename' => [
        1,
        'students/1/550e8400-e29b-41d4-a716-446655440000.jpeg',
    ],
    'generated PNG filename' => [
        1,
        'students/1/550e8400-e29b-41d4-a716-446655440000.png',
    ],
    'historical simple filename' => [
        1,
        'students/1/transcript.pdf',
    ],
    'historical hyphenated filename' => [
        1,
        'students/1/student-transcript.pdf',
    ],
    'historical underscore filename' => [
        1,
        'students/1/student_transcript.pdf',
    ],
    'alphanumeric filename' => [
        1,
        'students/1/Transcript2026.pdf',
    ],
    'multi-digit student identifier' => [
        123,
        'students/123/transcript.pdf',
    ],
    'numeric filename' => [
        1,
        'students/1/12345.pdf',
    ],
]);

it('rejects unsupported student document storage paths', function (
    int $studentId,
    string $path
): void {
    expect(
        StudentDocumentPath::isValid($studentId, $path)
    )->toBeFalse();
})->with([
    'empty path' => [
        1,
        '',
    ],
    'zero student identifier' => [
        0,
        'students/0/transcript.pdf',
    ],
    'negative student identifier' => [
        -1,
        'students/-1/transcript.pdf',
    ],
    'incorrect student identifier' => [
        1,
        'students/2/transcript.pdf',
    ],
    'different multi-digit identifier' => [
        1,
        'students/10/transcript.pdf',
    ],
    'noncanonical student identifier' => [
        1,
        'students/01/transcript.pdf',
    ],
    'incorrect root directory' => [
        1,
        'documents/1/transcript.pdf',
    ],
    'missing root directory' => [
        1,
        '1/transcript.pdf',
    ],
    'missing filename' => [
        1,
        'students/1/',
    ],
    'missing student directory' => [
        1,
        'students/transcript.pdf',
    ],
    'unexpected nested directory' => [
        1,
        'students/1/archive/transcript.pdf',
    ],
    'leading directory separator' => [
        1,
        '/students/1/transcript.pdf',
    ],
    'trailing directory separator' => [
        1,
        'students/1/transcript.pdf/',
    ],
    'duplicate directory separator' => [
        1,
        'students//1/transcript.pdf',
    ],
    'unsupported text extension' => [
        1,
        'students/1/transcript.txt',
    ],
    'unsupported spreadsheet extension' => [
        1,
        'students/1/transcript.xlsx',
    ],
    'unsupported image extension' => [
        1,
        'students/1/transcript.gif',
    ],
    'missing extension' => [
        1,
        'students/1/transcript',
    ],
    'empty extension' => [
        1,
        'students/1/transcript.',
    ],
    'uppercase extension' => [
        1,
        'students/1/transcript.PDF',
    ],
    'multiple filename extensions' => [
        1,
        'students/1/transcript.backup.pdf',
    ],
    'filename containing spaces' => [
        1,
        'students/1/student transcript.pdf',
    ],
    'hidden filename' => [
        1,
        'students/1/.transcript.pdf',
    ],
    'filename containing punctuation' => [
        1,
        'students/1/transcript!.pdf',
    ],
    'filename containing a control character' => [
        1,
        "students/1/transcript\n.pdf",
    ],
    'filename containing a null character' => [
        1,
        "students/1/transcript\0.pdf",
    ],
]);
