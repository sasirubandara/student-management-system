<?php

namespace App\Http\Controllers;

use App\Models\Examination;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Timetables\TimetableTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class TeacherController extends Controller
{
    /**
- Display teachers with optional search and filters.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Teacher::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => [
                'nullable',
                Rule::in([
                    Teacher::STATUS_ACTIVE,
                    Teacher::STATUS_INACTIVE,
                ]),
            ],
            'employed_from' => ['nullable', 'date_format:Y-m-d'],
            'employed_to' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:employed_from',
            ],
        ]);

        $search = trim($validated['search'] ?? '');
        $status = $validated['status'] ?? '';
        $employedFrom = $validated['employed_from'] ?? '';
        $employedTo = $validated['employed_to'] ?? '';

        $teachers = Teacher::query()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = "%{$search}%";

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('teacher_number', 'like', $term)
                        ->orWhere('first_name', 'like', $term)
                        ->orWhere('last_name', 'like', $term)
                        ->orWhere('email', 'like', $term);
                });
            })
            ->when($status !== '', function (Builder $query) use ($status): void {
                $query->where('status', $status);
            })
            ->when($employedFrom !== '', function (Builder $query) use ($employedFrom): void {
                $query->whereDate('employment_date', '>=', $employedFrom);
            })
            ->when($employedTo !== '', function (Builder $query) use ($employedTo): void {
                $query->whereDate('employment_date', '<=', $employedTo);
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $hasFilters = $search !== ''
            || $status !== ''
            || $employedFrom !== ''
            || $employedTo !== '';

        return view('teachers.index', compact(
            'teachers',
            'search',
            'status',
            'employedFrom',
            'employedTo',
            'hasFilters'
        ));
    }

    /**
- Display archived teachers.
     */
    public function archived(): View
    {
        Gate::authorize('viewArchived', Teacher::class);

        $teachers = Teacher::onlyTrashed()
            ->latest('deleted_at')
            ->paginate(10);

        return view('teachers.archived', compact('teachers'));
    }

    /**
- Restore an archived teacher.
     */
    public function restore(
        Request $request,
        Teacher $teacher,
        AuditLogger $auditLogger
    ): RedirectResponse {
        Gate::authorize('restore', $teacher);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        abort_unless($teacher->trashed(), 404);

        DB::transaction(function () use (
            $actor,
            $teacher,
            $auditLogger
        ): void {
            if (! $teacher->restore()) {
                throw new RuntimeException('Teacher restoration was cancelled.');
            }

            $auditLogger->record(
                'teacher.restored',
                $teacher,
                [
                    'changed_fields' => ['deleted_at'],
                ],
                actor: $actor
            );
        });

        return to_route('teachers.show', $teacher)
            ->with('success', 'Teacher restored successfully.');
    }

    /**
- Display an individual teacher profile.
     */
    public function show(Teacher $teacher): View
    {
        Gate::authorize('view', $teacher);

        return view('teachers.show', compact('teacher'));
    }

    /**
- Display the teacher editing form.
     */
    public function edit(Teacher $teacher): View
    {
        Gate::authorize('update', $teacher);

        return view('teachers.edit', compact('teacher'));
    }

    /**
- Update an existing teacher's information.
     */
    public function update(
        Request $request,
        Teacher $teacher,
        AuditLogger $auditLogger,
        TimetableTransaction $timetableTransaction
    ): RedirectResponse {
        Gate::authorize('update', $teacher);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $validated = $request->validate([
            'teacher_number' => [
                'required',
                'string',
                'max:20',
                Rule::unique('teachers', 'teacher_number')
                    ->ignore($teacher->id),
            ],

            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'employment_date' => ['required', 'date'],
            'status' => [
                'required',
                Rule::in([
                    Teacher::STATUS_ACTIVE,
                    Teacher::STATUS_INACTIVE,
                ]),
            ],
        ]);

        $timetableTransaction->run(function () use (
            $actor,
            $teacher,
            $validated,
            $auditLogger
        ): void {
            $lockedTeacher = Teacher::query()
                ->whereKey($teacher->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedTeacher->fill($validated);

            $changedFields = array_keys($lockedTeacher->getDirty());

            if ($changedFields === []) {
                return;
            }

            if (
                in_array('status', $changedFields, true)
                && $lockedTeacher->status !== Teacher::STATUS_ACTIVE
            ) {
                $hasScheduledLessons = TimetableEntry::query()
                    ->whereHas(
                        'teachingAssignment',
                        function (Builder $query) use ($lockedTeacher): void {
                            $query->where('teacher_id', $lockedTeacher->id);
                        }
                    )
                    ->exists();

                $hasUpcomingExaminations = Examination::query()
                    ->whereDate('exam_date', '>=', now()->toDateString())
                    ->whereNotNull('academic_term_id')
                    ->whereNotNull('start_time')
                    ->whereNotNull('end_time')
                    ->whereHas(
                        'teachingAssignment',
                        function (Builder $query) use ($lockedTeacher): void {
                            $query->where('teacher_id', $lockedTeacher->id);
                        }
                    )
                    ->exists();

                if ($hasScheduledLessons || $hasUpcomingExaminations) {
                    throw ValidationException::withMessages([
                        'status' => 'This teacher has scheduled lessons or upcoming examinations. '
                            .'Resolve those schedules before deactivating the teacher.',
                    ]);
                }
            }

            if (! $lockedTeacher->save()) {
                throw new RuntimeException('Teacher update was cancelled.');
            }

            $auditLogger->record(
                'teacher.updated',
                $lockedTeacher,
                [
                    'changed_fields' => $changedFields,
                ],
                actor: $actor
            );
        });

        return to_route('teachers.show', $teacher)
            ->with('success', 'Teacher information updated successfully.');
    }

    /**
- Archive a teacher using soft deletion.
     */
    public function destroy(
        Request $request,
        Teacher $teacher,
        AuditLogger $auditLogger,
        TimetableTransaction $timetableTransaction
    ): RedirectResponse {
        Gate::authorize('delete', $teacher);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $timetableTransaction->run(function () use (
            $actor,
            $teacher,
            $auditLogger
        ): void {
            $lockedTeacher = Teacher::query()
                ->whereKey($teacher->id)
                ->lockForUpdate()
                ->firstOrFail();

            $hasScheduledLessons = TimetableEntry::query()
                ->whereHas(
                    'teachingAssignment',
                    function (Builder $query) use ($lockedTeacher): void {
                        $query->where('teacher_id', $lockedTeacher->id);
                    }
                )
                ->exists();

            $hasUpcomingExaminations = Examination::query()
                ->whereDate('exam_date', '>=', now()->toDateString())
                ->whereNotNull('academic_term_id')
                ->whereNotNull('start_time')
                ->whereNotNull('end_time')
                ->whereHas(
                    'teachingAssignment',
                    function (Builder $query) use ($lockedTeacher): void {
                        $query->where('teacher_id', $lockedTeacher->id);
                    }
                )
                ->exists();

            if ($hasScheduledLessons || $hasUpcomingExaminations) {
                throw ValidationException::withMessages([
                    'teacher_id' => 'This teacher has scheduled lessons or upcoming examinations. '
                        .'Resolve those schedules before archiving.',
                ]);
            }

            if (! $lockedTeacher->delete()) {
                throw new RuntimeException('Teacher archive was cancelled.');
            }

            $auditLogger->record(
                'teacher.archived',
                $lockedTeacher,
                [
                    'changed_fields' => ['deleted_at'],
                ],
                actor: $actor
            );
        });

        return to_route('teachers.index')
            ->with('success', 'Teacher archived successfully.');
    }

    /**
- Display the teacher registration form.
     */
    public function create(): View
    {
        Gate::authorize('create', Teacher::class);

        return view('teachers.create');
    }

    /**
- Store a newly registered teacher.
     */
    public function store(
        Request $request,
        AuditLogger $auditLogger
    ): RedirectResponse {
        Gate::authorize('create', Teacher::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $validated = $request->validate([
            'teacher_number' => [
                'required',
                'string',
                'max:20',
                'unique:teachers,teacher_number',
            ],

            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'employment_date' => ['required', 'date'],
            'status' => [
                'required',
                Rule::in([
                    Teacher::STATUS_ACTIVE,
                    Teacher::STATUS_INACTIVE,
                ]),
            ],
        ]);

        $teacher = DB::transaction(function () use (
            $actor,
            $validated,
            $auditLogger
        ): Teacher {
            $teacher = Teacher::create($validated);

            if (! $teacher->wasRecentlyCreated || ! $teacher->exists || $teacher->getKey() === null) {
                throw new RuntimeException('Teacher creation was not persisted.');
            }

            $auditLogger->record(
                'teacher.created',
                $teacher,
                [
                    'changed_fields' => array_keys($validated),
                ],
                actor: $actor
            );

            return $teacher;
        });

        return to_route('teachers.show', $teacher)
            ->with('success', 'Teacher registered successfully.');
    }
}
