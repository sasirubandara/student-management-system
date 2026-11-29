<?php

namespace App\Services\Examinations;

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\Examination;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Services\AcademicCalendar\AcademicCalendarTransaction;
use App\Services\Timetables\TimetableTransaction;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ExaminationSchedulingService
{
    public function __construct(
        private readonly AcademicCalendarTransaction $calendarTransaction,
        private readonly TimetableTransaction $timetableTransaction,
    ) {}

    /**
     * Execute an examination write under shared scheduling locks.
     *
     * Attributes may be supplied directly or resolved after the
     * transaction acquires the required locks.
     *
     * @param  array<string, mixed>|Closure(): array<string, mixed>  $attributes
     */
    public function run(
        array|Closure $attributes,
        Closure $callback,
        ?Examination $ignore = null,
    ): mixed {
        return $this->calendarTransaction->run(
            fn () => $this->timetableTransaction->run(
                function () use ($attributes, $callback, $ignore): mixed {
                    // Resolve the latest attributes only after acquiring
                    // the calendar and timetable locks.
                    $resolvedAttributes = $attributes instanceof Closure
                        ? $attributes()
                        : $attributes;

                    $this->validateSchedule(
                        $resolvedAttributes,
                        $ignore
                    );

                    return $callback();
                }
            )
        );
    }

    private function validateSchedule(
        array $attributes,
        ?Examination $ignore,
    ): void {
        $termId = $attributes['academic_term_id'] ?? null;
        $startTime = $attributes['start_time'] ?? null;
        $endTime = $attributes['end_time'] ?? null;

        // Historical examinations may have no timetable details.
        if ($termId === null && $startTime === null && $endTime === null) {
            return;
        }

        // A scheduled examination must have all three fields.
        $validated = Validator::make($attributes, [
            'academic_term_id' => [
                'required',
                'integer',
                'exists:academic_terms,id',
            ],
            'teaching_assignment_id' => [
                'required',
                'integer',
                'exists:teaching_assignments,id',
            ],
            'exam_date' => [
                'required',
                'date_format:Y-m-d',
            ],
            'start_time' => [
                'required',
                'date_format:H:i',
            ],
            'end_time' => [
                'required',
                'date_format:H:i',
                'after:start_time',
            ],
        ])->validate();

        $term = AcademicTerm::query()
            ->with('academicYear')
            ->findOrFail($validated['academic_term_id']);

        $assignment = TeachingAssignment::query()
            ->with(['teacher', 'academicClass', 'subject'])
            ->findOrFail($validated['teaching_assignment_id']);

        $this->validateAssignment($term, $assignment);

        $examDate = $validated['exam_date'];

        if (
            $examDate < $term->start_date->toDateString()
            || $examDate > $term->end_date->toDateString()
        ) {
            throw ValidationException::withMessages([
                'exam_date' => 'The examination date must fall within the selected academic term.',
            ]);
        }

        $this->assertNoConflict(
            $assignment,
            $examDate,
            $validated['start_time'].':00',
            $validated['end_time'].':00',
            $ignore?->id,
        );
    }

    private function validateAssignment(
        AcademicTerm $term,
        TeachingAssignment $assignment,
    ): void {
        $teacher = $assignment->teacher;
        $academicClass = $assignment->academicClass;
        $subject = $assignment->subject;

        if (
            ! $teacher
            || $teacher->trashed()
            || $teacher->status !== Teacher::STATUS_ACTIVE
        ) {
            throw ValidationException::withMessages([
                'teaching_assignment_id' => 'The assigned teacher must be active.',
            ]);
        }

        if (
            ! $academicClass
            || $academicClass->trashed()
            || $academicClass->status !== AcademicClass::STATUS_ACTIVE
        ) {
            throw ValidationException::withMessages([
                'teaching_assignment_id' => 'The assigned class must be active.',
            ]);
        }

        if (
            ! $subject
            || $subject->trashed()
            || $subject->status !== Subject::STATUS_ACTIVE
        ) {
            throw ValidationException::withMessages([
                'teaching_assignment_id' => 'The assigned subject must be active.',
            ]);
        }

        if (
            ! $term->academicYear
            || (int) $academicClass->academic_year
                !== (int) $term->academicYear->year
        ) {
            throw ValidationException::withMessages([
                'academic_term_id' => 'The academic term must match the class academic year.',
            ]);
        }

        $assignedSubject = DB::table('academic_class_subject')
            ->where('academic_class_id', $academicClass->id)
            ->where('subject_id', $subject->id)
            ->exists();

        if (! $assignedSubject) {
            throw ValidationException::withMessages([
                'teaching_assignment_id' => 'The subject must belong to the academic class.',
            ]);
        }
    }

    private function assertNoConflict(
        TeachingAssignment $assignment,
        string $examDate,
        string $startTime,
        string $endTime,
        ?int $ignoreId,
    ): void {
        $conflict = Examination::query()
            ->whereDate('exam_date', $examDate)
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->when(
                $ignoreId !== null,
                fn (Builder $query) => $query->whereKeyNot($ignoreId)
            )
            ->whereHas(
                'teachingAssignment',
                function (Builder $query) use ($assignment): void {
                    $query->where(function (Builder $query) use ($assignment): void {
                        $query
                            ->where('teacher_id', $assignment->teacher_id)
                            ->orWhere(
                                'academic_class_id',
                                $assignment->academic_class_id
                            );
                    });
                }
            )
            ->exists();

        if ($conflict) {
            throw ValidationException::withMessages([
                'start_time' => 'The examination overlaps another examination for the selected teacher or class.',
            ]);
        }
    }
}
