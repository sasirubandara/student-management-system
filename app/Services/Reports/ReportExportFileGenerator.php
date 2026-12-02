<?php

namespace App\Services\Reports;

use App\Exports\AttendanceReportExport;
use App\Exports\ExaminationReportExport;
use App\Exports\StudentAcademicReportExport;
use App\Models\ReportExportRequest;
use App\Models\Student;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;

class ReportExportFileGenerator
{
    public function __construct(
        private readonly StudentAcademicReportService $studentReports,
        private readonly AttendanceReportService $attendanceReports,
        private readonly ExaminationReportService $examinationReports,
        private readonly ReportFilterService $reportFilters,
        private readonly ReportPresentationService $presentation,
        private readonly ReportPdfRendererResolver $pdfRenderers,
    ) {}

    public function generate(ReportExportRequest $export): string
    {
        $metadata = $this->presentation->metadata();

        $shared = [
            'branding' => $metadata['branding'],
            'institutionName' => $metadata['branding']['institution_name'],
            'generatedAt' => $metadata['generated_at'],
            'dateFormatter' => $this->presentation,
        ];

        $filters = $export->filters ?? [];

        [$data, $view, $excelExport, $orientation] = match (
            $export->report_type
        ) {
            ReportExportRequest::REPORT_STUDENT => $this->studentData(
                $filters,
                $shared
            ),
            ReportExportRequest::REPORT_ATTENDANCE => $this->attendanceData(
                $filters,
                $shared
            ),
            ReportExportRequest::REPORT_EXAMINATION => $this->examinationData(
                $filters,
                $shared
            ),
            default => throw new InvalidArgumentException(
                'Unsupported report type.'
            ),
        };

        return match ($export->format) {
            ReportExportRequest::FORMAT_PDF => $this->pdfRenderers
                ->resolve()
                ->render($view, $data, $orientation),

            ReportExportRequest::FORMAT_XLSX => Excel::raw(
                new $excelExport($data),
                ExcelWriter::XLSX
            ),

            default => throw new InvalidArgumentException(
                'Unsupported report format.'
            ),
        };
    }

    private function studentData(array $filters, array $shared): array
    {
        $studentId = $filters['student_id'] ?? null;

        if (! is_int($studentId)) {
            throw new InvalidArgumentException(
                'The student report requires a valid student ID.'
            );
        }

        $student = Student::withTrashed()->find($studentId);

        if ($student === null) {
            throw (new ModelNotFoundException)
                ->setModel(Student::class, [$studentId]);
        }

        return [
            array_merge(
                $this->studentReports->forExport($student),
                $shared
            ),
            'reports.exports.student-pdf',
            StudentAcademicReportExport::class,
            'portrait',
        ];
    }

    private function attendanceData(array $filters, array $shared): array
    {
        $query = $this->attendanceReports->sessionsQuery($filters);

        $data = array_merge([
            'sessions' => $query
                ->orderByDesc('attendance_date')
                ->orderByDesc('id')
                ->get(),
            'totalSessions' => (clone $this->attendanceReports
                ->sessionsQuery($filters))->count(),
            'attendanceSummary' => $this->attendanceReports
                ->attendanceSummary($filters),
            'filters' => $filters,
            'filterLabels' => $this->presentation->filterLabels(
                $this->reportFilters->displayLabels($filters)
            ),
        ], $shared);

        return [
            $data,
            'reports.exports.attendance-pdf',
            AttendanceReportExport::class,
            'landscape',
        ];
    }

    private function examinationData(array $filters, array $shared): array
    {
        $query = $this->examinationReports->examinationsQuery($filters);

        $data = array_merge([
            'examinations' => $query
                ->orderByDesc('exam_date')
                ->orderByDesc('id')
                ->get(),
            'totalExaminations' => (clone $this->examinationReports
                ->examinationsQuery($filters))->count(),
            'gradeSummary' => $this->examinationReports
                ->gradeSummary($filters),
            'filters' => $filters,
            'filterLabels' => $this->presentation->filterLabels(
                $this->reportFilters->displayLabels($filters)
            ),
        ], $shared);

        return [
            $data,
            'reports.exports.examination-pdf',
            ExaminationReportExport::class,
            'landscape',
        ];
    }
}
