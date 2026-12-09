<?php

use App\Services\Exports\CsvCellFormatter;

it('formats CSV text cells consistently', function (
    mixed $value,
    string $expected
): void {
    $formatter = new CsvCellFormatter;

    expect($formatter->text($value))
        ->toBe($expected);
})->with([
    'null value' => [null, ''],
    'empty value' => ['', ''],
    'integer value' => [123, '123'],
    'ordinary text' => ['Student', 'Student'],
    'leading zero identifier' => ['000123', '000123'],
    'plus-prefixed identifier' => ['+123', "'+123"],
    'negative-prefixed identifier' => ['-123', "'-123"],
    'ordinary apostrophe' => ["O'Connor", "O'Connor"],
    'Sinhala text' => ['කමල්', 'කමල්'],
    'Tamil text' => ['அருண்', 'அருண்'],
]);

it('preserves supported CSV telephone representations', function (
    mixed $value,
    string $expected
): void {
    $formatter = new CsvCellFormatter;

    expect($formatter->phone($value))
        ->toBe($expected);
})->with([
    'null telephone' => [null, ''],
    'empty telephone' => ['', ''],
    'local telephone' => [
        '0771234567',
        '0771234567',
    ],
    'international telephone' => [
        '+94771234567',
        '+94771234567',
    ],
    'formatted international telephone' => [
        '+94 (77) 123 4567',
        '+94 (77) 123 4567',
    ],
    'non-telephone negative value' => [
        '-123',
        "'-123",
    ],
    'non-telephone plus-prefixed text' => [
        '+Example',
        "'+Example",
    ],
]);
