<?php

use App\Models\AcademicClass;
use App\Models\AttendanceSession;
use App\Models\Examination;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Reports\AttendanceReportService;
use App\Services\Reports\ExaminationReportService;
use App\Services\Reports\ReportFilterService;
use App\Services\Reports\ReportPresentationService;
use App\Services\Reports\StudentAcademicReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Create synthetic records shared by each export scenario.
 *
 * Fixture creation is excluded from export timing.
 *
 * @return array<string, mixed>
 */
function makeReportExportBenchmarkContext(int $recordCount): array
{
    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $teacher = Teacher::factory()->create();
    $academicClass = AcademicClass::factory()->create();
    $subject = Subject::factory()->create();
    $student = Student::factory()->create();

    $assignment = TeachingAssignment::create([
        'teacher_id' => $teacher->id,
        'academic_class_id' => $academicClass->id,
        'subject_id' => $subject->id,
    ]);

    $enrollment = StudentEnrollment::create([
        'student_id' => $student->id,
        'academic_class_id' => $academicClass->id,
        'enrollment_date' => today()->subYear()->toDateString(),
        'status' => StudentEnrollment::STATUS_ACTIVE,
    ]);

    for ($i = 0; $i < $recordCount; $i++) {
        $date = today()->subDays($i)->toDateString();

        $session = AttendanceSession::create([
            'teaching_assignment_id' => $assignment->id,
            'attendance_date' => $date,
            'created_by' => $staff->id,
        ]);

        $session->studentAttendances()->create([
            'student_enrollment_id' => $enrollment->id,
            'status' => StudentAttendance::STATUS_PRESENT,
        ]);

        $examination = Examination::create([
            'teaching_assignment_id' => $assignment->id,
            'title' => 'Benchmark Examination '.($i + 1),
            'exam_type' => Examination::TYPE_QUIZ,
            'exam_date' => $date,
            'maximum_marks' => '100.00',
            'pass_marks' => '40.00',
            'created_by' => $staff->id,
        ]);

        $examination->results()->create([
            'student_enrollment_id' => $enrollment->id,
            'marks_obtained' => '75.00',
            'grade' => 'B',
        ]);
    }

    return compact(
        'staff',
        'student',
        'recordCount'
    );
}

it('benchmarks an academic report export', function (
    string $reportType,
    string $format
): void {
    $recordCount = (int) (
        getenv('REPORT_BENCHMARK_RECORD_COUNT') ?: 50
    );

    expect($recordCount)
        ->toBeGreaterThan(0)
        ->toBeLessThanOrEqual(500);

    $context = makeReportExportBenchmarkContext(
        $recordCount
    );

    $queryCount = 0;
    $queryTimeMs = 0.0;

    DB::listen(function (QueryExecuted $query) use (
        &$queryCount,
        &$queryTimeMs
    ): void {
        $queryCount++;
        $queryTimeMs += $query->time;
    });

    $routeName = match ($reportType) {
        'student' => "reports.students.export.$format",
        'attendance' => "reports.attendance.export.$format",
        'examination' => "reports.examinations.export.$format",
    };

    $url = $reportType === 'student'
        ? route($routeName, $context['student'])
        : route($routeName);

    // Do not include fixture creation in export timing.
    // Reset peak tracking after fixture generation.
    // This requires PHP 8.2 or later.
    memory_reset_peak_usage();

    $memoryBefore = memory_get_usage(true);
    $startedAt = hrtime(true);

    $response = $this->actingAs($context['staff'])
        ->get($url);

    $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

    $memoryAfter = memory_get_usage(true);
    $peakMemory = memory_get_peak_usage(true);

    $response->assertOk();

    $content = $response->getContent();

    $expectedContentType = $format === 'pdf'
        ? 'application/pdf'
        : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    $response->assertHeader(
        'Content-Type',
        $expectedContentType
    );

    if ($format === 'pdf') {
        expect(substr($content, 0, 5))
            ->toBe('%PDF-');
    } else {
        expect(substr($content, 0, 2))
            ->toBe('PK');
    }

    $result = [
        'scenario' => "$reportType.$format",
        'synthetic_records_per_category' => $recordCount,
        'attendance_sessions' => $recordCount,
        'student_attendance_records' => $recordCount,
        'examinations' => $recordCount,
        'examination_results' => $recordCount,
        'elapsed_ms' => round($elapsedMs, 2),
        'database_query_count' => $queryCount,
        'database_query_time_ms' => round(
            $queryTimeMs,
            2
        ),
        'non_database_elapsed_ms' => round(
            max(0, $elapsedMs - $queryTimeMs),
            2
        ),
        'memory_before_mb' => round(
            $memoryBefore / 1048576,
            2
        ),
        'memory_after_mb' => round(
            $memoryAfter / 1048576,
            2
        ),
        'process_peak_mb' => round(
            $peakMemory / 1048576,
            2
        ),
        'additional_peak_mb' => round(
            max(0, $peakMemory - $memoryBefore) / 1048576,
            2
        ),
        'file_size_bytes' => strlen($content),
        'php_memory_limit' => ini_get('memory_limit'),
    ];

    fwrite(
        STDERR,
        PHP_EOL
        .'REPORT EXPORT BENCHMARK'.PHP_EOL
        .json_encode($result, JSON_PRETTY_PRINT)
        .PHP_EOL
    );
})->with([
    'student PDF' => ['student', 'pdf'],
    'student XLSX' => ['student', 'excel'],
    'attendance PDF' => ['attendance', 'pdf'],
    'attendance XLSX' => ['attendance', 'excel'],
    'examination PDF' => ['examination', 'pdf'],
    'examination XLSX' => ['examination', 'excel'],
]);

it('profiles PDF export stages separately', function (
    string $reportType
): void {
    $recordCount = (int) (
        getenv('REPORT_BENCHMARK_RECORD_COUNT') ?: 50
    );

    expect($recordCount)
        ->toBeGreaterThan(0)
        ->toBeLessThanOrEqual(500);

    $context = makeReportExportBenchmarkContext($recordCount);

    $presentation = app(ReportPresentationService::class);
    $reportFilters = app(ReportFilterService::class);

    $metadata = $presentation->metadata();

    $presentationData = [
        'branding' => $metadata['branding'],
        'institutionName' => $metadata['branding']['institution_name'],
        'generatedAt' => $metadata['generated_at'],
        'dateFormatter' => $presentation,
    ];

    $filters = [];

    $dataStartedAt = hrtime(true);

    if ($reportType === 'student') {
        $data = array_merge(
            app(StudentAcademicReportService::class)
                ->forExport($context['student']),
            $presentationData
        );

        $viewName = 'reports.exports.student-pdf';
        $orientation = 'portrait';
    } elseif ($reportType === 'attendance') {
        $reports = app(AttendanceReportService::class);

        $sessionsQuery = $reports->sessionsQuery($filters);

        $data = array_merge([
            'sessions' => $sessionsQuery
                ->orderByDesc('attendance_date')
                ->orderByDesc('id')
                ->get(),
            'totalSessions' => (clone $sessionsQuery)->count(),
            'attendanceSummary' => $reports->attendanceSummary($filters),
            'filters' => $filters,
            'filterLabels' => $presentation->filterLabels(
                $reportFilters->displayLabels($filters)
            ),
        ], $presentationData);

        $viewName = 'reports.exports.attendance-pdf';
        $orientation = 'landscape';
    } else {
        $reports = app(ExaminationReportService::class);

        $examinationsQuery = $reports->examinationsQuery($filters);

        $data = array_merge([
            'examinations' => $examinationsQuery
                ->orderByDesc('exam_date')
                ->orderByDesc('id')
                ->get(),
            'totalExaminations' => (clone $examinationsQuery)->count(),
            'gradeSummary' => $reports->gradeSummary($filters),
            'filters' => $filters,
            'filterLabels' => $presentation->filterLabels(
                $reportFilters->displayLabels($filters)
            ),
        ], $presentationData);

        $viewName = 'reports.exports.examination-pdf';
        $orientation = 'landscape';
    }

    $dataMs = (hrtime(true) - $dataStartedAt) / 1_000_000;

    $bladeStartedAt = hrtime(true);

    $html = view($viewName, $data)->render();

    $bladeMs = (hrtime(true) - $bladeStartedAt) / 1_000_000;

    $fontVariant = getenv('REPORT_BENCHMARK_FONT') ?: 'dejavu';

    expect($fontVariant)->toBeIn([
        'dejavu',
        'helvetica',
    ]);

    if ($fontVariant === 'helvetica') {
        $originalFont = 'font-family: DejaVu Sans, sans-serif;';

        expect(substr_count($html, $originalFont))->toBe(1);

        $html = str_replace(
            $originalFont,
            'font-family: Helvetica, sans-serif;',
            $html
        );
    }

    $rowBreakVariant = getenv('REPORT_BENCHMARK_ROW_BREAK') ?: 'avoid';

    expect($rowBreakVariant)->toBeIn([
        'avoid',
        'auto',
    ]);

    if ($rowBreakVariant === 'auto') {
        $html = preg_replace(
            '/(\btr\s*\{\s*)page-break-inside:\s*avoid;(\s*\})/i',
            '$1page-break-inside: auto;$2',
            $html,
            -1,
            $replacements
        );

        expect($replacements)->toBe(1);
    }

    $tableLayoutVariant = getenv('REPORT_BENCHMARK_TABLE_LAYOUT') ?: 'auto';

    expect($tableLayoutVariant)->toBeIn([
        'auto',
        'fixed',
    ]);

    if ($tableLayoutVariant === 'fixed') {
        $originalCss = 'border-collapse: collapse;';

        expect(substr_count($html, $originalCss))->toBe(1);

        $html = str_replace(
            $originalCss,
            'border-collapse: collapse; table-layout: fixed;',
            $html
        );
    }

    memory_reset_peak_usage();

    $memoryBeforePdf = memory_get_usage(true);
    $pdfStartedAt = hrtime(true);

    $pdfContent = Pdf::loadHTML($html)
        ->setPaper('a4', $orientation)
        ->output();

    $pdfMs = (hrtime(true) - $pdfStartedAt) / 1_000_000;

    $pdfPeak = memory_get_peak_usage(true);

    expect(substr($pdfContent, 0, 5))->toBe('%PDF-');

    $result = [
        'report' => $reportType,
        'font_variant' => $fontVariant,
        'row_break_variant' => $rowBreakVariant,
        'table_layout_variant' => $tableLayoutVariant,
        'records_per_category' => $recordCount,
        'data_preparation_ms' => round($dataMs, 2),
        'blade_rendering_ms' => round($bladeMs, 2),
        'dompdf_generation_ms' => round($pdfMs, 2),
        'pdf_additional_peak_mb' => round(
            max(0, $pdfPeak - $memoryBeforePdf) / 1048576,
            2
        ),
        'html_size_bytes' => strlen($html),
        'pdf_size_bytes' => strlen($pdfContent),
    ];

    fwrite(
        STDERR,
        PHP_EOL
        .'PDF STAGE PROFILE'.PHP_EOL
        .json_encode($result, JSON_PRETTY_PRINT)
        .PHP_EOL
    );
})->with([
    'student' => ['student'],
    'attendance' => ['attendance'],
    'examination' => ['examination'],
]);
