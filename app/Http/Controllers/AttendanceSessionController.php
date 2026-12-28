<?php

namespace App\Http\Controllers;

use App\Models\AcademicClass;
use App\Models\AttendanceSession;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class AttendanceSessionController extends Controller
{
    /**
     * Display attendance sessions with optional search and filters.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', AttendanceSession::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'teacher_id' => [
                'nullable',
                'integer',
                Rule::exists('teachers', 'id'),
            ],
            'academic_class_id' => [
                'nullable',
                'integer',
                Rule::exists('academic_classes', 'id'),
            ],
            'subject_id' => [
                'nullable',
                'integer',
                Rule::exists('subjects', 'id'),
            ],
            'attendance_from' => ['nullable', 'date_format:Y-m-d'],
            'attendance_to' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:attendance_from',
            ],
        ]);

        $search = trim($validated['search'] ?? '');
        $teacherId = $validated['teacher_id'] ?? '';
        $academicClassId = $validated['academic_class_id'] ?? '';
        $subjectId = $validated['subject_id'] ?? '';
        $attendanceFrom = $validated['attendance_from'] ?? '';
        $attendanceTo = $validated['attendance_to'] ?? '';

        $attendanceSessions = AttendanceSession::query()
            ->with([
                'teachingAssignment.teacher',
                'teachingAssignment.academicClass',
                'teachingAssignment.subject',
                'creator',
            ])
            ->withCount('studentAttendances')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = "%{$search}%";

                $query->where(function (Builder $query) use ($term): void {
                    $query->whereHas(
                        'teachingAssignment.teacher',
                        function (Builder $teacherQuery) use ($term): void {
                            $teacherQuery->where('teacher_number', 'like', $term)
                                ->orWhere('first_name', 'like', $term)
                                ->orWhere('last_name', 'like', $term);
                        }
                    )
                        ->orWhereHas(
                            'teachingAssignment.academicClass',
                            function (Builder $classQuery) use ($term): void {
                                $classQuery->where('name', 'like', $term)
                                    ->orWhere('code', 'like', $term);
                            }
                        )
                        ->orWhereHas(
                            'teachingAssignment.subject',
                            function (Builder $subjectQuery) use ($term): void {
                                $subjectQuery->where('name', 'like', $term)
                                    ->orWhere('code', 'like', $term);
                            }
                        )
                        ->orWhereDate('attendance_date', 'like', $term);
                });
            })
            ->when(
                $teacherId !== '' || $academicClassId !== '' || $subjectId !== '',
                function (Builder $query) use (
                    $teacherId,
                    $academicClassId,
                    $subjectId
                ): void {
                    $query->whereHas(
                        'teachingAssignment',
                        function (Builder $assignmentQuery) use (
                            $teacherId,
                            $academicClassId,
                            $subjectId
                        ): void {
                            if ($teacherId !== '') {
                                $assignmentQuery->where('teacher_id', $teacherId);
                            }

                            if ($academicClassId !== '') {
                                $assignmentQuery->where(
                                    'academic_class_id',
                                    $academicClassId
                                );
                            }

                            if ($subjectId !== '') {
                                $assignmentQuery->where('subject_id', $subjectId);
                            }
                        }
                    );
                }
            )
            ->when($attendanceFrom !== '', function (Builder $query) use ($attendanceFrom): void {
                $query->whereDate('attendance_date', '>=', $attendanceFrom);
            })
            ->when($attendanceTo !== '', function (Builder $query) use ($attendanceTo): void {
                $query->whereDate('attendance_date', '<=', $attendanceTo);
            })
            ->latest('attendance_date')
            ->paginate(10)
            ->withQueryString();

        $teachers = Teacher::withTrashed()
            ->whereHas('teachingAssignments.attendanceSessions')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        $academicClasses = AcademicClass::withTrashed()
            ->whereHas('teachingAssignments.attendanceSessions')
            ->orderBy('name')
            ->get();

        $subjects = Subject::withTrashed()
            ->whereHas('teachingAssignments.attendanceSessions')
            ->orderBy('name')
            ->get();

        $hasFilters = $search !== ''
            || $teacherId !== ''
            || $academicClassId !== ''
            || $subjectId !== ''
            || $attendanceFrom !== ''
            || $attendanceTo !== '';

        return view('attendance-sessions.index', compact(
            'attendanceSessions',
            'teachers',
            'academicClasses',
            'subjects',
            'search',
            'teacherId',
            'academicClassId',
            'subjectId',
            'attendanceFrom',
            'attendanceTo',
            'hasFilters'
        ));
    }

    /**
     * Display the attendance session creation form.
     */
    public function create(): View
    {
        Gate::authorize('create', AttendanceSession::class);

        $teachingAssignments = TeachingAssignment::query()
            ->whereHas('teacher', function (Builder $query): void {
                $query->where('status', Teacher::STATUS_ACTIVE);
            })
            ->whereHas('academicClass', function (Builder $query): void {
                $query->where('status', AcademicClass::STATUS_ACTIVE);
            })
            ->whereHas('subject', function (Builder $query): void {
                $query->where('status', Subject::STATUS_ACTIVE);
            })
            ->with([
                'teacher',
                'academicClass',
                'subject',
            ])
            ->latest()
            ->get();

        return view('attendance-sessions.create', compact(
            'teachingAssignments'
        ));
    }

    /**
     * Store a new attendance session.
     */
    public function store(
        Request $request,
        AuditLogger $auditLogger,
        NotificationService $notificationService
    ): RedirectResponse {
        Gate::authorize('create', AttendanceSession::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $validated = $request->validate([
            'teaching_assignment_id' => [
                'required',
                'integer',
                'exists:teaching_assignments,id',
            ],

            'attendance_date' => [
                'required',
                'date',
                'before_or_equal:today',
            ],
        ]);

        $validated['attendance_date'] = Carbon::parse($validated['attendance_date'])->toDateString();

        $attendanceSession = DB::transaction(function () use (
            $validated,
            $actor,
            $auditLogger,
            $notificationService
        ): AttendanceSession {
            // Serialize session creation and reassignment on the same assignment row.
            $assignment = TeachingAssignment::query()
                ->lockForUpdate()
                ->find($validated['teaching_assignment_id']);

            // Keep the related records eligible until the session and its audit commit.
            $teacher = Teacher::query()->sharedLock()->find($assignment?->teacher_id);
            $academicClass = AcademicClass::query()->sharedLock()->find($assignment?->academic_class_id);
            $subject = Subject::query()->sharedLock()->find($assignment?->subject_id);

            if (
                ! $assignment
                || $teacher?->status !== Teacher::STATUS_ACTIVE
                || $academicClass?->status !== AcademicClass::STATUS_ACTIVE
                || $subject?->status !== Subject::STATUS_ACTIVE
            ) {
                throw ValidationException::withMessages([
                    'teaching_assignment_id' => 'The selected teaching assignment is unavailable. '
                        .'Select an active teacher, academic class and subject.',
                ]);
            }

            $duplicate = AttendanceSession::query()
                ->where('teaching_assignment_id', $assignment->id)
                ->whereDate('attendance_date', $validated['attendance_date'])
                ->lockForUpdate()
                ->first(['id']);

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'teaching_assignment_id' => 'An attendance session already exists for this teaching assignment and date.',
                ]);
            }

            $attendanceSession = AttendanceSession::create([
                'teaching_assignment_id' => $assignment->id,
                'attendance_date' => $validated['attendance_date'],
                'created_by' => $actor->id,
            ]);

            if (
                ! $attendanceSession->wasRecentlyCreated
                || ! $attendanceSession->exists
                || $attendanceSession->getKey() === null
            ) {
                throw new RuntimeException('Attendance session creation was not persisted.');
            }

            // Record attendance session creation in the audit log.
            $auditLogger->record(
                'attendance.session_created',
                $attendanceSession,
                [
                    'changed_fields' => [
                        'teaching_assignment_id',
                        'attendance_date',
                        'created_by',
                    ],
                ],
                actor: $actor
            );

            // Notify other active users.
            $notificationService->notifyOtherActiveUsers(
                actor: $actor,
                event: 'attendance.session_created',
                title: 'New attendance session created',
                message: 'An attendance session for '
                    .$academicClass->name
                    .' — '
                    .$subject->name
                    .' with '
                    .$teacher->first_name
                    .' '
                    .$teacher->last_name
                    .' has been created.',
                url: route('attendance-sessions.show', $attendanceSession),
                icon: 'calendar-check',
            );

            return $attendanceSession;
        }, 3);

        return to_route('attendance-sessions.show', $attendanceSession)
            ->with('success', 'Attendance session created successfully.');
    }

    /**
     * Display an individual attendance session.
     */
    public function show(AttendanceSession $attendanceSession): View
    {
        Gate::authorize('view', $attendanceSession);

        $attendanceSession->load([
            'teachingAssignment.teacher',
            'teachingAssignment.academicClass',
            'teachingAssignment.subject',
            'creator',
            'studentAttendances.studentEnrollment.student',
        ]);

        /*
         * Retrieve active enrollments belonging to the class
         * associated with this teaching assignment.
         */
        $eligibleEnrollments = StudentEnrollment::query()
            ->where(
                'academic_class_id',
                $attendanceSession->teachingAssignment->academic_class_id
            )
            ->where('status', StudentEnrollment::STATUS_ACTIVE)
            ->whereHas('student', function (Builder $query): void {
                $query->where('status', Student::STATUS_ACTIVE)
                    ->whereNull('deleted_at');
            })
            ->with('student')
            ->orderBy('id')
            ->get();

        return view('attendance-sessions.show', compact(
            'attendanceSession',
            'eligibleEnrollments'
        ));
    }

    /**
     * Remove an attendance session that has no attendance records.
     */
    public function destroy(
        Request $request,
        AttendanceSession $attendanceSession,
        AuditLogger $auditLogger
    ): RedirectResponse {
        Gate::authorize('delete', $attendanceSession);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $deleted = DB::transaction(function () use (
            $actor,
            $attendanceSession,
            $auditLogger
        ): bool {
            $lockedSession = AttendanceSession::query()
                ->whereKey($attendanceSession->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSession->studentAttendances()->exists()) {
                return false;
            }

            if (! $lockedSession->delete()) {
                throw new RuntimeException('Attendance session deletion was cancelled.');
            }

            $auditLogger->record(
                'attendance.session_deleted',
                $lockedSession,
                [
                    'changed_fields' => ['deleted'],
                ],
                actor: $actor
            );

            return true;
        });

        if (! $deleted) {
            return to_route('attendance-sessions.show', $attendanceSession)
                ->withErrors([
                    'attendance_session' => 'This session cannot be removed because it contains '
                        .'student attendance records. Attendance history must be preserved.',
                ]);
        }

        return to_route('attendance-sessions.index')
            ->with('success', 'Attendance session removed successfully.');
    }
}
