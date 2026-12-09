<?php

use App\Exports\AttendanceReportExport;
use App\Exports\ExaminationReportExport;
use App\Exports\StudentAcademicReportExport;
use App\Models\Student;
use App\Services\Reports\ReportPresentationService;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Generate and inspect an actual XLSX workbook.
 */
function inspectAcademicSecurityWorkbook(
    object $export,
    Closure $assertions
): void {
    $content = Excel::raw(
        $export,
        ExcelWriter::XLSX
    );

    $path = tempnam(
        sys_get_temp_dir(),
        'academic-xlsx-security-'
    );

    if ($path === false) {
        throw new RuntimeException(
            'Unable to create temporary workbook.'
        );
    }

    try {
        file_put_contents($path, $content);

        $workbook = IOFactory::load($path);

        try {
            $assertions(
                $workbook->getActiveSheet()
            );
        } finally {
            $workbook->disconnectWorksheets();
        }
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

/**
 * Assert that a workbook contains no formula-typed cells.
 */
function assertAcademicWorkbookHasNoFormulas(
    Worksheet $sheet
): void {
    foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
        expect(
            $sheet->getCell($coordinate)->getDataType()
        )->not->toBe(DataType::TYPE_FORMULA);
    }
}

/**
 * Build the minimum report data required by each exporter.
 */
function makeAcademicXlsxSecurityExport(
    string $reportType,
    array $overrides = []
): object {
    $shared = [
        'institutionName' => 'Synthetic Institution',
        'generatedAt' => '2026-01-15 10:00:00',
        'branding' => [],
        'dateFormatter' => app(
            ReportPresentationService::class
        ),
        'filters' => [],
        'filterLabels' => [
            'academic_class' => 'All Classes',
            'subject' => 'All Subjects',
            'start_date' => 'Any Date',
            'end_date' => 'Any Date',
        ],
    ];

    return match ($reportType) {
        'attendance' => new AttendanceReportExport(
            array_replace($shared, [
                'sessions' => collect(),
                'totalSessions' => 0,
                'attendanceSummary' => collect(),
            ], $overrides)
        ),

        'examination' => new ExaminationReportExport(
            array_replace($shared, [
                'examinations' => collect(),
                'totalExaminations' => 0,
                'gradeSummary' => collect(),
            ], $overrides)
        ),

        'student' => new StudentAcademicReportExport(
            array_replace($shared, [
                'student' => new Student([
                    'student_number' => '000123',
                    'first_name' => 'Synthetic',
                    'last_name' => 'Student',
                    'status' => Student::STATUS_ACTIVE,
                ]),
                'enrollmentStats' => [
                    'total' => 0,
                    'active' => 0,
                    'completed' => 0,
                    'withdrawn' => 0,
                ],
                'enrollments' => collect(),
                'attendanceSummary' => collect(),
                'attendanceRecords' => collect(),
                'gradeSummary' => collect(),
                'examinationResults' => collect(),
            ], $overrides)
        ),

        default => throw new InvalidArgumentException(
            'Unsupported synthetic report type.'
        ),
    };
}

it('preserves institution information as explicit XLSX text', function (
    string $reportType
): void {
    $export = makeAcademicXlsxSecurityExport(
        $reportType,
        [
            'institutionName' => '=1+1',
            'branding' => [
                'institution_email' => 'office@example.test',
                'institution_phone' => '+94 11 234 5678',
                'institution_address' => 'Colombo, Sri Lanka',
            ],
        ]
    );

    inspectAcademicSecurityWorkbook(
        $export,
        function (Worksheet $sheet): void {
            $expectedCells = [
                'A1' => '=1+1',
                'D1' => 'Institution Email',
                'E1' => 'office@example.test',
                'D2' => 'Institution Phone',
                'E2' => '+94 11 234 5678',
                'D3' => 'Institution Address',
                'E3' => 'Colombo, Sri Lanka',
            ];

            foreach ($expectedCells as $coordinate => $value) {
                $cell = $sheet->getCell($coordinate);

                expect($cell->getValue())
                    ->toBe($value);

                expect($cell->getDataType())
                    ->toBe(DataType::TYPE_STRING);
            }

            assertAcademicWorkbookHasNoFormulas($sheet);
        }
    );
})->with([
    'student academic report' => ['student'],
    'attendance report' => ['attendance'],
    'examination report' => ['examination'],
]);

it('preserves multilingual institution information in XLSX exports', function (
    string $reportType,
    string $institutionName
): void {
    $export = makeAcademicXlsxSecurityExport(
        $reportType,
        [
            'institutionName' => $institutionName,
        ]
    );

    inspectAcademicSecurityWorkbook(
        $export,
        function (Worksheet $sheet) use ($institutionName): void {
            $cell = $sheet->getCell('A1');

            expect($cell->getValue())
                ->toBe($institutionName);

            expect($cell->getDataType())
                ->toBe(DataType::TYPE_STRING);

            assertAcademicWorkbookHasNoFormulas($sheet);
        }
    );
})->with([
    'student report Sinhala' => [
        'student',
        'ආදර්ශ විද්‍යාලය',
    ],
    'student report Tamil' => [
        'student',
        'மாதிரி பாடசாலை',
    ],
    'attendance report Sinhala' => [
        'attendance',
        'ආදර්ශ විද්‍යාලය',
    ],
    'attendance report Tamil' => [
        'attendance',
        'மாதிரி பாடசாலை',
    ],
    'examination report Sinhala' => [
        'examination',
        'ආදර්ශ විද්‍යාලය',
    ],
    'examination report Tamil' => [
        'examination',
        'மாதிரி பாடசாலை',
    ],
]);

it('preserves student identifiers and names as explicit XLSX text', function (
    string $studentNumber,
    string $firstName,
    string $lastName
): void {
    $student = new Student([
        'student_number' => $studentNumber,
        'first_name' => $firstName,
        'last_name' => $lastName,
        'status' => Student::STATUS_ACTIVE,
    ]);

    $export = makeAcademicXlsxSecurityExport(
        'student',
        [
            'student' => $student,
        ]
    );

    inspectAcademicSecurityWorkbook(
        $export,
        function (Worksheet $sheet) use ($studentNumber, $firstName, $lastName): void {
            expect($sheet->getCell('A5')->getValue())
                ->toBe('Student Number');

            expect($sheet->getCell('B5')->getValue())
                ->toBe($studentNumber);

            expect($sheet->getCell('B5')->getDataType())
                ->toBe(DataType::TYPE_STRING);

            expect($sheet->getCell('A6')->getValue())
                ->toBe('Student Name');

            expect($sheet->getCell('B6')->getValue())
                ->toBe($firstName.' '.$lastName);

            expect($sheet->getCell('B6')->getDataType())
                ->toBe(DataType::TYPE_STRING);

            assertAcademicWorkbookHasNoFormulas($sheet);
        }
    );
})->with([
    'identifier with leading zeros' => [
        '000123',
        'Alex',
        'Perera',
    ],
    'ordinary student information' => [
        'STU-2026-001',
        'Alex',
        'Silva',
    ],
    'formula-like student name' => [
        'STU-2026-002',
        '=1+1',
        'Student',
    ],
    'Sinhala student information' => [
        'STU-2026-003',
        'කමල්',
        'පෙරේරා',
    ],
    'Tamil student information' => [
        'STU-2026-004',
        'அருண்',
        'குமார்',
    ],
]);
