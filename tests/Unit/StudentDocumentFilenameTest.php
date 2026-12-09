<?php

use App\Services\Documents\StudentDocumentFilename;

it('sanitizes student document filenames', function (
    string $filename,
    string $expected
): void {
    expect(
        StudentDocumentFilename::sanitize($filename)
    )->toBe($expected);
})->with([
    'ordinary PDF filename' => [
        'transcript.pdf',
        'transcript.pdf',
    ],
    'ordinary JPG filename' => [
        'student-photo.jpg',
        'student-photo.jpg',
    ],
    'ordinary PNG filename' => [
        'document.png',
        'document.png',
    ],
    'uppercase extension' => [
        'Transcript.PDF',
        'Transcript.PDF',
    ],
    'filename containing spaces' => [
        'Student Academic Record.pdf',
        'Student Academic Record.pdf',
    ],
    'filename containing underscores' => [
        'student_record.pdf',
        'student_record.pdf',
    ],
    'filename containing multiple periods' => [
        'academic.record.2026.pdf',
        'academic.record.2026.pdf',
    ],
    'leading and trailing whitespace' => [
        '  transcript.pdf  ',
        'transcript.pdf',
    ],
    'empty filename' => [
        '',
        'document',
    ],
    'whitespace-only filename' => [
        '   ',
        'document',
    ],
    'single dot filename' => [
        '.',
        'document',
    ],
    'double dot filename' => [
        '..',
        'document',
    ],
    'Sinhala filename' => [
        'ශිෂ්‍ය වාර්තාව.pdf',
        'ශිෂ්‍ය වාර්තාව.pdf',
    ],
    'Tamil filename' => [
        'மாணவர் பதிவு.pdf',
        'மாணவர் பதிவு.pdf',
    ],
]);

it('limits document filenames to 255 characters', function (): void {
    $filename = str_repeat('a', 300).'.pdf';

    $sanitized = StudentDocumentFilename::sanitize(
        $filename
    );

    expect(mb_strlen($sanitized))->toBe(255);
});

it('limits multibyte filenames without splitting characters', function (): void {
    $filename = str_repeat('අ', 300);

    $sanitized = StudentDocumentFilename::sanitize(
        $filename
    );

    expect(mb_strlen($sanitized))->toBe(255);

    expect(mb_check_encoding($sanitized, 'UTF-8'))
        ->toBeTrue();
});

it('preserves ordinary filenames when sanitized repeatedly', function (): void {
    $filename = 'Student Academic Record.pdf';

    $sanitized = StudentDocumentFilename::sanitize(
        $filename
    );

    expect(
        StudentDocumentFilename::sanitize($sanitized)
    )->toBe($sanitized);
});
