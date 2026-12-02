<?php

use App\Models\AcademicClass;
use App\Models\AttendanceSession;
use App\Models\Examination;
use App\Models\ExaminationResult;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Reports\ChromeReportPdfRenderer;
use App\Services\Reports\ReportExportFileGenerator;
use Barryvdh\DomPDF\Facade\Pdf;

it('preserves the rendered content of synchronous PDF reports', function (
    string $reportType,
    string $routeName,
    string $expectedView
): void {
    $this->freezeTime();

    config()->set('report-exports.pdf_renderer', 'dompdf');

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
        'is_active' => true,
    ]);

    $teacher = Teacher::factory()->create();
    $academicClass = AcademicClass::factory()->create();
    $subject = Subject::factory()->create();

    $assignment = TeachingAssignment::create([
        'teacher_id' => $teacher->id,
        'academic_class_id' => $academicClass->id,
        'subject_id' => $subject->id,
    ]);

    $student = Student::factory()->create([
        'student_number' => 'STU-PDF-PARITY-001',
        'first_name' => 'සිංහල',
        'last_name' => 'தமிழ்',
    ]);

    $enrollment = StudentEnrollment::create([
        'student_id' => $student->id,
        'academic_class_id' => $academicClass->id,
        'enrollment_date' => today()->subMonth()->toDateString(),
        'status' => StudentEnrollment::STATUS_ACTIVE,
    ]);

    $session = AttendanceSession::create([
        'teaching_assignment_id' => $assignment->id,
        'attendance_date' => today()->subDay()->toDateString(),
        'created_by' => $staff->id,
    ]);

    StudentAttendance::create([
        'attendance_session_id' => $session->id,
        'student_enrollment_id' => $enrollment->id,
        'status' => StudentAttendance::STATUS_PRESENT,
        'remarks' => 'Attendance parity',
    ]);

    $examination = Examination::create([
        'teaching_assignment_id' => $assignment->id,
        'title' => 'Parity Examination',
        'exam_type' => Examination::TYPE_QUIZ,
        'exam_date' => today()->toDateString(),
        'maximum_marks' => '100.00',
        'pass_marks' => '40.00',
        'created_by' => $staff->id,
    ]);

    ExaminationResult::create([
        'examination_id' => $examination->id,
        'student_enrollment_id' => $enrollment->id,
        'marks_obtained' => '90.00',
        'grade' => 'A',
        'remarks' => 'Examination parity',
    ]);

    $filters = $reportType === ReportExportRequest::REPORT_STUDENT
        ? ['student_id' => $student->id]
        : [
            'academic_class_id' => $academicClass->id,
            'subject_id' => $subject->id,
        ];

    $routeParameters = $reportType === ReportExportRequest::REPORT_STUDENT
        ? [$student]
        : $filters;

    $captured = [];

    // Capture actual rendered Blade HTML before DomPDF converts it.
    Pdf::shouldReceive('loadView')
        ->twice()
        ->andReturnUsing(
            function (string $viewName, array $data) use (
                &$captured
            ) {
                $captured[] = [
                    'view' => $viewName,
                    'data' => $data,
                    'html' => view($viewName, $data)->render(),
                ];

                $pdf = Mockery::mock(
                    Barryvdh\DomPDF\PDF::class
                );

                $pdf->shouldReceive('setPaper')
                    ->once()
                    ->andReturnSelf();

                $pdf->shouldReceive('output')
                    ->once()
                    ->andReturn('%PDF-1.4 parity fixture');

                return $pdf;
            }
        );

    // Existing synchronous report.
    $this->actingAs($staff)
        ->get(route($routeName, $routeParameters))
        ->assertOk();

    // New asynchronous generator.
    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => $reportType,
        'format' => ReportExportRequest::FORMAT_PDF,
        'filters' => $filters,
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $content = app(ReportExportFileGenerator::class)
        ->generate($export);

    expect($content)->toBe('%PDF-1.4 parity fixture')
        ->and($captured)->toHaveCount(2)
        ->and($captured[0]['view'])->toBe($expectedView)
        ->and($captured[1]['view'])->toBe($expectedView)
        ->and($captured[1]['html'])
        ->toBe($captured[0]['html']);

    if ($reportType === ReportExportRequest::REPORT_STUDENT) {
        expect($captured[1]['html'])
            ->toContain('සිංහල')
            ->toContain('தமிழ்')
            ->toContain('STU-PDF-PARITY-001')
            ->toContain('Parity Examination')
            ->toContain('Enrollment History')
            ->toContain('Attendance History')
            ->toContain('Examination Results');
    }

    // Run real Chromium rendering only when explicitly enabled.
    // Normal test runs remain independent of browser installation.
    if (getenv('RUN_CHROME_REPORT_DIAGNOSTICS') === '1') {
        $orientation = match ($reportType) {
            'student' => 'portrait',
            'attendance', 'examination' => 'landscape',
        };

        $renderer = app(ChromeReportPdfRenderer::class);

        $startedAt = hrtime(true);

        $memoryBefore = memory_get_usage(true);

        $pdfContent = $renderer->render(
            $expectedView,
            $captured[0]['data'],
            $orientation
        );

        $durationSeconds = (hrtime(true) - $startedAt)
            / 1_000_000_000;

        $memoryAfter = memory_get_usage(true);

        $memoryPeak = memory_get_peak_usage(true);

        $memoryDeltaMb = ($memoryAfter - $memoryBefore)
            / 1024 / 1024;

        $peakMemoryMb = $memoryPeak / 1024 / 1024;

        $pdfSizeKb = strlen($pdfContent) / 1024;

        fwrite(STDOUT, sprintf(
            "\n%s Chromium PDF:\n".
            "  Duration: %.3f seconds\n".
            "  PDF size: %.2f KB\n".
            "  Memory change: %.2f MB\n".
            "  Process peak memory: %.2f MB\n",
            ucfirst($reportType),
            $durationSeconds,
            $pdfSizeKb,
            $memoryDeltaMb,
            $peakMemoryMb
        ));

        expect($pdfContent)
            ->toStartWith('%PDF-');

        $directory = storage_path(
            'app/private/report-export-diagnostics'
        );

        if (! is_dir($directory)
            && ! mkdir($directory, 0755, true)
            && ! is_dir($directory)) {
            throw new RuntimeException(
                'Unable to create the diagnostic directory.'
            );
        }

        $path = $directory."/{$reportType}-chromium.pdf";

        if (file_put_contents($path, $pdfContent) === false) {
            throw new RuntimeException(
                'Unable to save the diagnostic PDF.'
            );
        }

        fwrite(STDOUT, "\nGenerated: {$path}\n");
    }

    // Confirm the configured Chromium adapter is selected
    // without starting a real browser during normal tests.
    config()->set('report-exports.pdf_renderer', 'chrome');

    $orientation = $reportType === 'student'
        ? 'portrait'
        : 'landscape';

    $chrome = Mockery::mock(ChromeReportPdfRenderer::class);

    $chrome->shouldReceive('render')
        ->once()
        ->with(
            $expectedView,
            Mockery::type('array'),
            $orientation
        )
        ->andReturn('%PDF-1.4 chromium test fixture');

    app()->instance(
        ChromeReportPdfRenderer::class,
        $chrome
    );

    // Resolve a fresh generator using the mocked Chrome adapter.
    $chromeContent = app(ReportExportFileGenerator::class)
        ->generate($export);

    expect($chromeContent)
        ->toBe('%PDF-1.4 chromium test fixture');
})->with([
    'student PDF' => [
        'student',
        'reports.students.export.pdf',
        'reports.exports.student-pdf',
    ],
    'attendance PDF' => [
        'attendance',
        'reports.attendance.export.pdf',
        'reports.exports.attendance-pdf',
    ],
    'examination PDF' => [
        'examination',
        'reports.examinations.export.pdf',
        'reports.exports.examination-pdf',
    ],
]);
