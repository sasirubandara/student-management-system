<?php

namespace App\Http\Controllers;

use App\Models\AcademicClass;
use App\Models\Examination;
use App\Models\Subject;
use App\Models\TeachingAssignment;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Timetables\TimetableTransaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AcademicClassSubjectController extends Controller
{
    /**
     * Assign subjects to an academic class.
     */
    public function store(
        Request $request,
        AcademicClass $academicClass,
        AuditLogger $auditLogger
    ): RedirectResponse {
        Gate::authorize('update', $academicClass);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $validated = $request->validate([
            'subject_ids' => [
                'required',
                'array',
                'min:1',
            ],

            'subject_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('subjects', 'id')
                    ->where('status', Subject::STATUS_ACTIVE)
                    ->whereNull('deleted_at'),
            ],
        ]);

        DB::transaction(function () use (
            $actor,
            $academicClass,
            $validated,
            $auditLogger
        ): void {
            $changes = $academicClass->subjects()->syncWithoutDetaching(
                $validated['subject_ids']
            );

            $attached = $changes['attached'];

            // Verify the complete batch before auditing any new assignment.
            if ($attached !== [] && $academicClass->subjects()->whereKey($attached)->count() !== count($attached)) {
                throw new RuntimeException('One or more subject assignments were not persisted.');
            }

            foreach ($attached as $subjectId) {
                $auditLogger->record(
                    'academic_class.subject_assigned',
                    $academicClass,
                    [
                        'subject_id' => (int) $subjectId,
                    ],
                    actor: $actor
                );
            }
        });

        return to_route('academic-classes.show', $academicClass)
            ->with('success', 'Subjects assigned successfully.');
    }

    /**
     * Remove a subject assignment from an academic class.
     */
    public function destroy(
        Request $request,
        AcademicClass $academicClass,
        Subject $subject,
        AuditLogger $auditLogger,
        TimetableTransaction $timetableTransaction
    ): RedirectResponse {
        Gate::authorize('update', $academicClass);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $timetableTransaction->run(function () use (
            $actor,
            $academicClass,
            $subject,
            $auditLogger
        ): void {
            $lockedClass = AcademicClass::query()
                ->whereKey($academicClass->id)
                ->lockForUpdate()
                ->firstOrFail();

            $exists = $lockedClass->subjects()
                ->whereKey($subject->id)
                ->exists();

            abort_unless($exists, 404);

            $scheduledAssignmentIds = TeachingAssignment::query()
                ->where('academic_class_id', $lockedClass->id)
                ->where('subject_id', $subject->id)
                ->select('id');

            $hasScheduledLessons = TimetableEntry::query()
                ->whereIn(
                    'teaching_assignment_id',
                    $scheduledAssignmentIds
                )
                ->exists();

            if ($hasScheduledLessons) {
                throw ValidationException::withMessages([
                    'subject_id' => 'This subject has scheduled lessons for the class. '
                        .'Remove the relevant timetable entries before '
                        .'removing the subject assignment.',
                ]);
            }

            $hasUpcomingExaminations = Examination::query()
                ->whereIn(
                    'teaching_assignment_id',
                    $scheduledAssignmentIds
                )
                ->whereDate('exam_date', '>=', now()->toDateString())
                ->whereNotNull('academic_term_id')
                ->whereNotNull('start_time')
                ->whereNotNull('end_time')
                ->exists();

            if ($hasUpcomingExaminations) {
                throw ValidationException::withMessages([
                    'subject_id' => 'This subject is used by upcoming '
                        .'scheduled examinations for this class. '
                        .'Resolve those examinations before removing '
                        .'the subject assignment.',
                ]);
            }

            if ($lockedClass->subjects()->detach($subject->id) !== 1) {
                throw new RuntimeException('Subject assignment removal was not persisted.');
            }

            $auditLogger->record(
                'academic_class.subject_removed',
                $lockedClass,
                [
                    'subject_id' => $subject->getKey(),
                ],
                actor: $actor
            );
        });

        return to_route('academic-classes.show', $academicClass)
            ->with('success', 'Subject removed from the class successfully.');
    }
}
