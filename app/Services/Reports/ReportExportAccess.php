<?php

namespace App\Services\Reports;

use App\Models\AttendanceSession;
use App\Models\Examination;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ReportExportAccess
{
    public function findAuthorized(
        User $user,
        string $uuid
    ): ReportExportRequest {
        // Never reveal exports owned by another user.
        $export = ReportExportRequest::query()
            ->where('uuid', $uuid)
            ->where('requested_by', $user->id)
            ->firstOrFail();

        $this->authorizeExport($user, $export);

        return $export;
    }

    public function authorizeExport(
        User $user,
        ReportExportRequest $export
    ): void {
        abort_unless($user->isActive(), 403);

        // The authorization method must also be safe when called
        // with a model obtained outside findAuthorized().
        abort_unless(
            $export->requested_by === $user->id,
            404
        );

        $gate = Gate::forUser($user);

        switch ($export->report_type) {
            case ReportExportRequest::REPORT_STUDENT:
                $studentId = $export->filters['student_id'] ?? null;

                if (! is_int($studentId)) {
                    throw new NotFoundHttpException;
                }

                $student = Student::withTrashed()
                    ->findOrFail($studentId);

                if ($student->trashed()) {
                    $gate->authorize(
                        'viewArchived',
                        Student::class
                    );
                } else {
                    $gate->authorize('view', $student);
                }

                break;

            case ReportExportRequest::REPORT_ATTENDANCE:
                $gate->authorize(
                    'viewAny',
                    AttendanceSession::class
                );

                break;

            case ReportExportRequest::REPORT_EXAMINATION:
                $gate->authorize(
                    'viewAny',
                    Examination::class
                );

                break;

            default:
                throw new NotFoundHttpException;
        }
    }
}
