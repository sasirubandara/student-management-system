<?php

use App\Services\Reports\ReportExportPath;

it('constructs canonical private report export paths', function (
    string $format
): void {
    $uuid = '12345678-1234-4234-8234-123456789abc';

    $token = '87654321-4321-4321-8321-cba987654321';

    expect(ReportExportPath::file(
        $uuid,
        $token,
        $format
    ))->toBe(
        "report-exports/{$uuid}/{$token}/report.{$format}"
    );
})->with([
    'PDF report' => ['pdf'],
    'XLSX report' => ['xlsx'],
]);

it('constructs canonical private report export directories', function (): void {
    $uuid = '12345678-1234-4234-8234-123456789abc';

    expect(ReportExportPath::directory($uuid))
        ->toBe("report-exports/{$uuid}");
});

it('rejects invalid export identifiers when constructing report paths', function (
    string $uuid
): void {
    $token = '87654321-4321-4321-8321-cba987654321';

    expect(fn () => ReportExportPath::file(
        $uuid,
        $token,
        'pdf'
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => ReportExportPath::directory(
        $uuid
    ))->toThrow(InvalidArgumentException::class);
})->with([
    'empty identifier' => [''],
    'ordinary text' => ['invalid-identifier'],
    'incorrect UUID length' => ['12345678-1234'],
    'non-hexadecimal identifier' => [
        'zzzzzzzz-1234-4234-8234-123456789abc',
    ],
    'identifier with leading whitespace' => [
        ' 12345678-1234-4234-8234-123456789abc',
    ],
    'identifier with trailing whitespace' => [
        '12345678-1234-4234-8234-123456789abc ',
    ],
]);

it('rejects invalid processing tokens when constructing report paths', function (
    string $token
): void {
    $uuid = '12345678-1234-4234-8234-123456789abc';

    expect(fn () => ReportExportPath::file(
        $uuid,
        $token,
        'pdf'
    ))->toThrow(InvalidArgumentException::class);
})->with([
    'empty token' => [''],
    'ordinary text' => ['invalid-token'],
    'incorrect UUID length' => ['87654321-4321'],
    'non-hexadecimal token' => [
        'zzzzzzzz-4321-4321-8321-cba987654321',
    ],
]);

it('rejects unsupported report file formats', function (
    string $format
): void {
    $uuid = '12345678-1234-4234-8234-123456789abc';

    $token = '87654321-4321-4321-8321-cba987654321';

    expect(fn () => ReportExportPath::file(
        $uuid,
        $token,
        $format
    ))->toThrow(InvalidArgumentException::class);
})->with([
    'empty format' => [''],
    'CSV format' => ['csv'],
    'HTML format' => ['html'],
    'text format' => ['txt'],
    'unsupported Excel format' => ['xls'],
    'uppercase PDF format' => ['PDF'],
]);
