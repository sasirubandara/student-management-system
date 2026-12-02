<?php

use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\Reports\ReportExportFileGenerator;

it('generates a structurally valid academic report', function (
    string $reportType,
    string $format
): void {
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $filters = [];

    if ($reportType === ReportExportRequest::REPORT_STUDENT) {
        $student = Student::factory()->create();

        $filters = [
            'student_id' => $student->id,
        ];
    }

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => $reportType,
        'format' => $format,
        'filters' => $filters,
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $content = app(ReportExportFileGenerator::class)
        ->generate($export);

    expect($content)
        ->toBeString()
        ->not->toBeEmpty();

    if ($format === ReportExportRequest::FORMAT_PDF) {
        expect(str_starts_with($content, '%PDF-'))
            ->toBeTrue();

        expect(str_contains($content, '%%EOF'))
            ->toBeTrue();

        return;
    }

    // XLSX files use the ZIP container format.
    expect(str_starts_with($content, 'PK'))
        ->toBeTrue();

    $temporaryFile = tempnam(
        sys_get_temp_dir(),
        'report-export-'
    );

    if ($temporaryFile === false) {
        throw new RuntimeException(
            'Unable to create a temporary XLSX test file.'
        );
    }

    try {
        $written = file_put_contents(
            $temporaryFile,
            $content
        );

        expect($written)->toBe(strlen($content));

        $archive = new ZipArchive;

        $result = $archive->open($temporaryFile);

        expect($result)->toBeTrue();

        try {
            expect(
                $archive->locateName('[Content_Types].xml')
            )->not->toBeFalse();

            expect(
                $archive->locateName('xl/workbook.xml')
            )->not->toBeFalse();

            expect(
                $archive->locateName('xl/worksheets/sheet1.xml')
            )->not->toBeFalse();
        } finally {
            $archive->close();
        }
    } finally {
        unlink($temporaryFile);
    }
})->with([
    'student PDF' => ['student', 'pdf'],
    'student XLSX' => ['student', 'xlsx'],
    'attendance PDF' => ['attendance', 'pdf'],
    'attendance XLSX' => ['attendance', 'xlsx'],
    'examination PDF' => ['examination', 'pdf'],
    'examination XLSX' => ['examination', 'xlsx'],
]);

it('rejects unsupported report formats', function (): void {
    $staff = User::factory()->create();

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => 'html',
        'filters' => [],
    ]);

    expect(
        fn () => app(ReportExportFileGenerator::class)
            ->generate($export)
    )->toThrow(InvalidArgumentException::class);
});

it('rejects unsupported report types', function (): void {
    $staff = User::factory()->create();

    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => 'unknown',
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => [],
    ]);

    expect(
        fn () => app(ReportExportFileGenerator::class)
            ->generate($export)
    )->toThrow(InvalidArgumentException::class);
});
