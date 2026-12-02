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
use App\Services\Reports\ReportExportFileGenerator;
use PhpOffice\PhpSpreadsheet\IOFactory;

function parityWorkbookRows(string $content): array
{
    $path = tempnam(sys_get_temp_dir(), 'sms_parity_');

    if ($path === false) {
        throw new RuntimeException('Cannot create XLSX test file.');
    }

    try {
        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException('Cannot write XLSX test file.');
        }

        $workbook = IOFactory::load($path);

        try {
            return $workbook->getActiveSheet()->toArray(
                null,
                true,
                false,
                false
            );
        } finally {
            $workbook->disconnectWorksheets();
        }
    } finally {
        @unlink($path);
    }
}

it('preserves the content of synchronous Excel reports', function (
    string $reportType,
    string $routeName
): void {
    $this->freezeTime();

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
        'student_number' => 'STU-PARITY-001',
        'first_name' => 'Parity',
        'last_name' => 'Student',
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
        'remarks' => 'Parity attendance',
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
        'remarks' => 'Parity result',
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

    // Existing synchronous export, with its original authorization.
    $response = $this->actingAs($staff)->get(
        route($routeName, $routeParameters)
    );

    $response->assertOk();

    $synchronousRows = parityWorkbookRows(
        $response->getContent()
    );

    // New asynchronous generator, using the same report records.
    $export = ReportExportRequest::create([
        'requested_by' => $staff->id,
        'report_type' => $reportType,
        'format' => ReportExportRequest::FORMAT_XLSX,
        'filters' => $filters,
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $asynchronousContent = app(
        ReportExportFileGenerator::class
    )->generate($export);

    $asynchronousRows = parityWorkbookRows(
        $asynchronousContent
    );

    expect($asynchronousRows)
        ->toEqual($synchronousRows);

})->with([
    'student academic workbook' => [
        'student',
        'reports.students.export.excel',
    ],
    'attendance workbook' => [
        'attendance',
        'reports.attendance.export.excel',
    ],
    'examination workbook' => [
        'examination',
        'reports.examinations.export.excel',
    ],
]);
