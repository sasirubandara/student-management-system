<?php

namespace App\Services\Reports;

use App\Models\AttendanceSession;
use App\Models\Examination;
use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

class ReportExportRequestCreator
{
    /**
     * Validate and authorize a new asynchronous report request.
     *
     * @param  array<string, mixed>  $input
     */
    public function create(User $requester, array $input): ReportExportRequest
    {
        if (! $requester->isActive()) {
            throw new AuthorizationException(
                'Inactive users cannot request report exports.'
            );
        }

        $base = Validator::make($input, [
            'report_type' => [
                'required',
                Rule::in([
                    ReportExportRequest::REPORT_STUDENT,
                    ReportExportRequest::REPORT_ATTENDANCE,
                    ReportExportRequest::REPORT_EXAMINATION,
                ]),
            ],
            'format' => [
                'required',
                Rule::in([
                    ReportExportRequest::FORMAT_PDF,
                    ReportExportRequest::FORMAT_XLSX,
                ]),
            ],
        ])->validate();

        $type = $base['report_type'];

        if ($type === ReportExportRequest::REPORT_STUDENT) {
            $validated = Validator::make($input, [
                'student_id' => ['required', 'integer'],
                'filters' => ['prohibited'],
            ])->validate();

            $student = Student::withTrashed()
                ->findOrFail($validated['student_id']);

            if ($student->trashed()) {
                Gate::forUser($requester)->authorize(
                    'viewArchived',
                    Student::class
                );
            } else {
                Gate::forUser($requester)->authorize(
                    'view',
                    $student
                );
            }

            $filters = ['student_id' => $student->id];
        } else {
            $validated = Validator::make($input, [
                'student_id' => ['prohibited'],
                'filters' => [
                    'sometimes',
                    'array:academic_class_id,subject_id,start_date,end_date',
                ],
                'filters.academic_class_id' => [
                    'nullable',
                    'integer',
                    Rule::exists('academic_classes', 'id'),
                ],
                'filters.subject_id' => [
                    'nullable',
                    'integer',
                    Rule::exists('subjects', 'id'),
                ],
                'filters.start_date' => [
                    'nullable',
                    'date_format:Y-m-d',
                ],
                'filters.end_date' => [
                    'nullable',
                    'date_format:Y-m-d',
                    'after_or_equal:filters.start_date',
                ],
            ])->validate();

            $model = $type === ReportExportRequest::REPORT_ATTENDANCE
                ? AttendanceSession::class
                : Examination::class;

            Gate::forUser($requester)->authorize(
                'viewAny',
                $model
            );

            $filters = $validated['filters'] ?? [];
        }

        $export = ReportExportRequest::create([
            'requested_by' => $requester->id,
            'report_type' => $type,
            'format' => $base['format'],
            'filters' => $filters,
            'status' => ReportExportRequest::STATUS_PENDING,
        ]);

        if (
            ! $export->wasRecentlyCreated
            || ! $export->exists
            || $export->getKey() === null
        ) {
            throw new RuntimeException('Report export request was not persisted.');
        }

        return $export;
    }
}
