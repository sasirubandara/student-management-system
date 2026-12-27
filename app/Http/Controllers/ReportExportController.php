<?php

namespace App\Http\Controllers;

use App\Exports\AttendanceReportExport;
use App\Exports\ExaminationReportExport;
use App\Exports\StudentAcademicReportExport;
use App\Models\AttendanceSession;
use App\Models\Examination;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Reports\AttendanceReportService;
use App\Services\Reports\ExaminationReportService;
use App\Services\Reports\ReportExportContent;
use App\Services\Reports\ReportFilterService;
use App\Services\Reports\ReportPresentationService;
use App\Services\Reports\StudentAcademicReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

class ReportExportController extends Controller
{
    public function studentPdf(
        Student $student,
        StudentAcademicReportService $reports,
        ReportPresentationService $presentation,
        AuditLogger $auditLogger
    ): Response {
        if ($student->trashed()) {
            Gate::authorize('viewArchived', Student::class);
        } else {
            Gate::authorize('view', $student);
        }

        $actor = auth()->user();

        $data = array_merge(
            $reports->forExport($student),
            $this->presentationData($presentation)
        );

        // Generate the document before recording the export.
        $pdfContent = Pdf::loadView(
            'reports.exports.student-pdf',
            $data
        )
            ->setPaper('a4', 'portrait')
            ->output();

        return $this->directDownload(
            content: $pdfContent,
            format: 'pdf',
            reportType: 'student_academic',
            auditLogger: $auditLogger,
            actor: $actor,
            student: $student
        );
    }

    /**
- Export a filtered attendance report as PDF.
     */
    public function attendancePdf(
        Request $request,
        ReportFilterService $reportFilters,
        AttendanceReportService $attendanceReports,
        ReportPresentationService $presentation,
        AuditLogger $auditLogger
    ): Response {
        Gate::authorize('viewAny', AttendanceSession::class);

        $actor = $request->user();

        $filters = $reportFilters->validate($request);

        $filterLabels = $presentation->filterLabels(
            $reportFilters->displayLabels($filters)
        );

        $sessionsQuery = $attendanceReports->sessionsQuery($filters);

        $totalSessions = (clone $sessionsQuery)->count();

        $sessions = $sessionsQuery
            ->orderByDesc('attendance_date')
            ->orderByDesc('id')
            ->get();

        $attendanceSummary = $attendanceReports
            ->attendanceSummary($filters);

        $presentationData = $this->presentationData($presentation);

        $pdfContent = Pdf::loadView(
            'reports.exports.attendance-pdf',
            array_merge(
                compact(
                    'sessions',
                    'totalSessions',
                    'attendanceSummary',
                    'filters',
                    'filterLabels'
                ),
                $presentationData
            )
        )
            ->setPaper('a4', 'landscape')
            ->output();

        return $this->directDownload(
            content: $pdfContent,
            format: 'pdf',
            reportType: 'attendance',
            auditLogger: $auditLogger,
            actor: $actor,
            filters: $filters
        );
    }

    /**
- Export a filtered examination report as PDF.
     */
    public function examinationsPdf(
        Request $request,
        ReportFilterService $reportFilters,
        ExaminationReportService $examinationReports,
        ReportPresentationService $presentation,
        AuditLogger $auditLogger
    ): Response {
        Gate::authorize('viewAny', Examination::class);

        $actor = $request->user();

        $filters = $reportFilters->validate($request);

        $filterLabels = $presentation->filterLabels(
            $reportFilters->displayLabels($filters)
        );

        $examinationsQuery = $examinationReports
            ->examinationsQuery($filters);

        $totalExaminations = (clone $examinationsQuery)->count();

        $examinations = $examinationsQuery
            ->orderByDesc('exam_date')
            ->orderByDesc('id')
            ->get();

        $gradeSummary = $examinationReports->gradeSummary($filters);

        $presentationData = $this->presentationData($presentation);

        $pdfContent = Pdf::loadView(
            'reports.exports.examination-pdf',
            array_merge(
                compact(
                    'examinations',
                    'totalExaminations',
                    'gradeSummary',
                    'filters',
                    'filterLabels'
                ),
                $presentationData
            )
        )
            ->setPaper('a4', 'landscape')
            ->output();

        return $this->directDownload(
            content: $pdfContent,
            format: 'pdf',
            reportType: 'examinations',
            auditLogger: $auditLogger,
            actor: $actor,
            filters: $filters
        );
    }

    /**
- Export a student's complete academic history as XLSX.
     */
    public function studentExcel(
        Student $student,
        StudentAcademicReportService $reports,
        ReportPresentationService $presentation,
        AuditLogger $auditLogger
    ): Response {
        if ($student->trashed()) {
            Gate::authorize('viewArchived', Student::class);
        } else {
            Gate::authorize('view', $student);
        }

        $actor = auth()->user();

        $data = array_merge(
            $reports->forExport($student),
            $this->presentationData($presentation)
        );

        $content = Excel::raw(
            new StudentAcademicReportExport($data),
            ExcelWriter::XLSX
        );

        return $this->directDownload(
            content: $content,
            format: 'xlsx',
            reportType: 'student_academic',
            auditLogger: $auditLogger,
            actor: $actor,
            student: $student
        );
    }

    /**
- Export filtered attendance records as an Excel workbook.
     */
    public function attendanceExcel(
        Request $request,
        ReportFilterService $reportFilters,
        AttendanceReportService $attendanceReports,
        ReportPresentationService $presentation,
        AuditLogger $auditLogger
    ): Response {
        Gate::authorize('viewAny', AttendanceSession::class);

        $actor = $request->user();

        $filters = $reportFilters->validate($request);

        $filterLabels = $presentation->filterLabels(
            $reportFilters->displayLabels($filters)
        );

        $sessionsQuery = $attendanceReports
            ->sessionsQuery($filters);

        $totalSessions = (clone $sessionsQuery)->count();

        $sessions = $sessionsQuery
            ->orderByDesc('attendance_date')
            ->orderByDesc('id')
            ->get();

        $attendanceSummary = $attendanceReports
            ->attendanceSummary($filters);

        $data = array_merge(
            [
                'sessions' => $sessions,
                'totalSessions' => $totalSessions,
                'attendanceSummary' => $attendanceSummary,
                'filters' => $filters,
                'filterLabels' => $filterLabels,
            ],
            $this->presentationData($presentation)
        );

        $content = Excel::raw(
            new AttendanceReportExport($data),
            ExcelWriter::XLSX
        );

        return $this->directDownload(
            content: $content,
            format: 'xlsx',
            reportType: 'attendance',
            auditLogger: $auditLogger,
            actor: $actor,
            filters: $filters
        );
    }

    /**
- Export filtered examinations as an Excel workbook.
     */
    public function examinationsExcel(
        Request $request,
        ReportFilterService $reportFilters,
        ExaminationReportService $examinationReports,
        ReportPresentationService $presentation,
        AuditLogger $auditLogger
    ): Response {
        Gate::authorize('viewAny', Examination::class);

        $actor = $request->user();

        $filters = $reportFilters->validate($request);

        $filterLabels = $presentation->filterLabels(
            $reportFilters->displayLabels($filters)
        );

        $examinationsQuery = $examinationReports
            ->examinationsQuery($filters);

        $totalExaminations = (clone $examinationsQuery)->count();

        $examinations = $examinationsQuery
            ->orderByDesc('exam_date')
            ->orderByDesc('id')
            ->get();

        $gradeSummary = $examinationReports
            ->gradeSummary($filters);

        $data = array_merge(
            [
                'examinations' => $examinations,
                'totalExaminations' => $totalExaminations,
                'gradeSummary' => $gradeSummary,
                'filters' => $filters,
                'filterLabels' => $filterLabels,
            ],
            $this->presentationData($presentation)
        );

        $content = Excel::raw(
            new ExaminationReportExport($data),
            ExcelWriter::XLSX
        );

        return $this->directDownload(
            content: $content,
            format: 'xlsx',
            reportType: 'examinations',
            auditLogger: $auditLogger,
            actor: $actor,
            filters: $filters
        );
    }

    private function directDownload(
        string $content,
        string $format,
        string $reportType,
        AuditLogger $auditLogger,
        User $actor,
        ?Student $student = null,
        array $filters = []
    ): Response {
        ReportExportContent::assertValidSignature($content, $format);

        if (($reportType === 'student_academic') !== ($student !== null)) {
            throw new RuntimeException('Invalid report subject.');
        }

        [$event, $basename] = match ($reportType) {
            'student_academic' => ['reports.student.exported', 'student-academic-report-'.$student->id],
            'attendance' => ['reports.attendance.exported', 'attendance-report'],
            'examinations' => ['reports.examinations.exported', 'examination-report'],
        };

        $properties = ['format' => $format, 'report_type' => $reportType];

        if ($student === null) {
            $properties['filters_applied'] = collect($filters)
                ->contains(fn ($value) => $value !== null && $value !== '');
        }

        $response = response($content, 200, [
            'Content-Type' => ReportExportContent::mimeType($format),
            'Content-Disposition' => 'attachment; filename="'.$basename.'.'.$format.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        // Keep rendering outside the transaction and release the response only after auditing.
        DB::transaction(function () use ($auditLogger, $event, $student, $properties, $actor): void {
            $auditLogger->record(
                event: $event,
                auditable: $student,
                properties: $properties,
                actor: $actor
            );
        });

        return $response;
    }

    /**
- Build shared presentation data for PDF and Excel reports.
     *
- @return array<string, mixed>
     */
    private function presentationData(
        ReportPresentationService $presentation
    ): array {
        $metadata = $presentation->metadata();

        return [
            'branding' => $metadata['branding'],
            'institutionName' => $metadata['branding']['institution_name'],
            'generatedAt' => $metadata['generated_at'],
            'dateFormatter' => $presentation,
        ];
    }
}
