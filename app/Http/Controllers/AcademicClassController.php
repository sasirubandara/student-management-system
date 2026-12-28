<?php

namespace App\Http\Controllers;

use App\Models\AcademicClass;
use App\Models\AcademicYear;
use App\Models\Examination;
use App\Models\Subject;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\AcademicCalendar\AcademicCalendarTransaction;
use App\Services\AuditLogger;
use App\Services\Timetables\TimetableTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class AcademicClassController extends Controller
{
    /**
- Display academic classes with optional search.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', AcademicClass::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $search = trim($validated['search'] ?? '');

        $academicClasses = AcademicClass::query()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = "%{$search}%";

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('name', 'like', $term)
                        ->orWhere('code', 'like', $term);
                });
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('academic-classes.index', compact(
            'academicClasses',
            'search'
        ));
    }

    /**
- Display the class creation form.
     */
    public function create(): View
    {
        Gate::authorize('create', AcademicClass::class);

        $academicYears = AcademicYear::query()
            ->orderByDesc('year')
            ->get();

        return view('academic-classes.create', compact('academicYears'));
    }

    /**
- Store a newly created class.
     */
    public function store(
        Request $request,
        AuditLogger $auditLogger,
        AcademicCalendarTransaction $calendarTransaction
    ): RedirectResponse {
        Gate::authorize('create', AcademicClass::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:20', 'unique:academic_classes,code'],
            'grade_level' => ['required', 'integer', 'between:1,13'],
            'academic_year' => [
                'required',
                'integer',
                'between:2000,2100',
                Rule::exists('academic_years', 'year'),
            ],
            'description' => ['nullable', 'string', 'max:5000'],
            'status' => [
                'required',
                Rule::in([
                    AcademicClass::STATUS_ACTIVE,
                    AcademicClass::STATUS_INACTIVE,
                ]),
            ],
        ]);

        $academicClass = $calendarTransaction->run(function () use (
            $actor,
            $validated,
            $auditLogger
        ): AcademicClass {
            // Recheck after acquiring the calendar lock.
            // This prevents a concurrent academic-year renumbering
            // from invalidating the earlier request validation.
            $yearExists = AcademicYear::query()
                ->where('year', $validated['academic_year'])
                ->exists();

            if (! $yearExists) {
                throw ValidationException::withMessages([
                    'academic_year' => 'The selected academic year is no longer registered.',
                ]);
            }

            $academicClass = AcademicClass::query()->create($validated);

            if (
                ! $academicClass->wasRecentlyCreated
                || ! $academicClass->exists
                || $academicClass->getKey() === null
            ) {
                throw new RuntimeException('Academic class creation was not persisted.');
            }

            $auditLogger->record(
                'academic_class.created',
                $academicClass,
                [
                    'changed_fields' => array_keys($validated),
                ],
                actor: $actor
            );

            return $academicClass;
        });

        return to_route('academic-classes.index')
            ->with('success', 'Academic class created successfully.');
    }

    /**
- Display an individual class and its assigned subjects.
     */
    public function show(AcademicClass $academicClass): View
    {
        Gate::authorize('view', $academicClass);

        $registeredAcademicYear = AcademicYear::query()
            ->where('year', $academicClass->academic_year)
            ->first();

        // Load the subjects already assigned to this class.
        $academicClass->load('subjects');

        // Find active subjects that haven't been assigned yet.
        $availableSubjects = Subject::query()
            ->where('status', Subject::STATUS_ACTIVE)
            ->whereNotIn(
                'id',
                $academicClass->subjects->modelKeys()
            )
            ->orderBy('name')
            ->get();

        return view('academic-classes.show', compact(
            'academicClass',
            'availableSubjects',
            'registeredAcademicYear'
        ));
    }

    /**
- Display the class editing form.
     */
    public function edit(AcademicClass $academicClass): View
    {
        Gate::authorize('update', $academicClass);

        $academicYears = AcademicYear::query()
            ->orderByDesc('year')
            ->get();

        return view('academic-classes.edit', compact(
            'academicClass',
            'academicYears'
        ));
    }

    /**
- Update an existing class.
     */
    public function update(
        Request $request,
        AcademicClass $academicClass,
        AuditLogger $auditLogger,
        TimetableTransaction $timetableTransaction,
        AcademicCalendarTransaction $calendarTransaction
    ): RedirectResponse {
        Gate::authorize('update', $academicClass);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],

            'code' => [
                'required',
                'string',
                'max:20',
                Rule::unique('academic_classes', 'code')
                    ->ignore($academicClass->id),
            ],

            'grade_level' => ['required', 'integer', 'between:1,13'],
            'academic_year' => [
                'required',
                'integer',
                'between:2000,2100',
                Rule::when(
                    (string) $request->input('academic_year') !==
                        (string) $academicClass->academic_year,
                    [Rule::exists('academic_years', 'year')]
                ),
            ],
            'description' => ['nullable', 'string', 'max:5000'],
            'status' => [
                'required',
                Rule::in([
                    AcademicClass::STATUS_ACTIVE,
                    AcademicClass::STATUS_INACTIVE,
                ]),
            ],
        ]);

        $calendarTransaction->run(function () use (
            $actor,
            $academicClass,
            $validated,
            $auditLogger,
            $timetableTransaction
        ): void {
            $timetableTransaction->run(function () use (
                $actor,
                $academicClass,
                $validated,
                $auditLogger
            ): void {
                $lockedClass = AcademicClass::query()
                    ->whereKey($academicClass->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedClass->fill($validated);

                $changedFields = array_keys($lockedClass->getDirty());

                if ($changedFields === []) {
                    return;
                }

                // Recheck the academic year inside the locks.
                // Historical classes may retain an unregistered
                // year if that value has not changed.
                if (in_array('academic_year', $changedFields, true)) {
                    $yearExists = AcademicYear::query()
                        ->where('year', $lockedClass->academic_year)
                        ->exists();

                    if (! $yearExists) {
                        throw ValidationException::withMessages([
                            'academic_year' => 'The selected academic year is no longer registered.',
                        ]);
                    }
                }

                $protectedFields = [
                    'academic_year',
                    'status',
                ];

                $hasProtectedChange = array_intersect(
                    $changedFields,
                    $protectedFields
                ) !== [];

                if ($hasProtectedChange) {
                    $hasScheduledLessons = TimetableEntry::query()
                        ->whereHas(
                            'teachingAssignment',
                            function (Builder $query) use ($lockedClass): void {
                                $query->where(
                                    'academic_class_id',
                                    $lockedClass->id
                                );
                            }
                        )
                        ->exists();

                    if ($hasScheduledLessons) {
                        throw ValidationException::withMessages([
                            'academic_year' => 'This academic class has scheduled lessons. '
                                .'Remove its timetable entries before changing '
                                .'its academic year or status.',
                        ]);
                    }

                    $examinations = Examination::query()
                        ->whereHas(
                            'teachingAssignment',
                            fn (Builder $query) => $query->where(
                                'academic_class_id',
                                $lockedClass->id
                            )
                        );

                    // The academic year is part of historical examination identity.
                    if (
                        in_array('academic_year', $changedFields, true)
                        && (clone $examinations)->exists()
                    ) {
                        throw ValidationException::withMessages([
                            'academic_year' => 'This class has examination records. '
                                .'Its academic year cannot be changed while those '
                                .'records exist.',
                        ]);
                    }

                    // Do not deactivate a class with upcoming scheduled examinations.
                    if (
                        in_array('status', $changedFields, true)
                        && $lockedClass->status !== AcademicClass::STATUS_ACTIVE
                        && (clone $examinations)
                            ->whereDate('exam_date', '>=', now()->toDateString())
                            ->whereNotNull('academic_term_id')
                            ->whereNotNull('start_time')
                            ->whereNotNull('end_time')
                            ->exists()
                    ) {
                        throw ValidationException::withMessages([
                            'status' => 'This class has upcoming scheduled examinations. '
                                .'Resolve those schedules before deactivating it.',
                        ]);
                    }
                }

                if (! $lockedClass->save()) {
                    throw new RuntimeException('Academic class update was cancelled.');
                }

                $auditLogger->record(
                    'academic_class.updated',
                    $lockedClass,
                    [
                        'changed_fields' => $changedFields,
                    ],
                    actor: $actor
                );
            });
        });

        return to_route('academic-classes.show', $academicClass)
            ->with('success', 'Academic class updated successfully.');
    }

    /**
- Soft-delete an academic class.
     */
    public function destroy(
        Request $request,
        AcademicClass $academicClass,
        AuditLogger $auditLogger,
        TimetableTransaction $timetableTransaction
    ): RedirectResponse {
        Gate::authorize('delete', $academicClass);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $timetableTransaction->run(function () use (
            $actor,
            $academicClass,
            $auditLogger
        ): void {
            $lockedClass = AcademicClass::query()
                ->whereKey($academicClass->id)
                ->lockForUpdate()
                ->firstOrFail();

            $hasScheduledLessons = TimetableEntry::query()
                ->whereHas(
                    'teachingAssignment',
                    function (Builder $query) use ($lockedClass): void {
                        $query->where(
                            'academic_class_id',
                            $lockedClass->id
                        );
                    }
                )
                ->exists();

            if ($hasScheduledLessons) {
                throw ValidationException::withMessages([
                    'academic_class_id' => 'This academic class has scheduled lessons. '
                        .'Remove its timetable entries before archiving it.',
                ]);
            }

            $hasUpcomingExaminations = Examination::query()
                ->whereDate('exam_date', '>=', now()->toDateString())
                ->whereNotNull('academic_term_id')
                ->whereNotNull('start_time')
                ->whereNotNull('end_time')
                ->whereHas(
                    'teachingAssignment',
                    fn (Builder $query) => $query->where(
                        'academic_class_id',
                        $lockedClass->id
                    )
                )
                ->exists();

            if ($hasUpcomingExaminations) {
                throw ValidationException::withMessages([
                    'academic_class_id' => 'This class has upcoming scheduled '
                        .'examinations. Resolve those schedules before archiving.',
                ]);
            }

            $auditProperties = [
                'record' => [
                    'name' => $lockedClass->name,
                    'code' => $lockedClass->code,
                    'academic_year' => $lockedClass->academic_year,
                ],
                'changed_fields' => ['deleted_at'],
            ];

            if (! $lockedClass->delete()) {
                throw new RuntimeException('Academic class archive was cancelled.');
            }

            $auditLogger->record(
                'academic_class.archived',
                $lockedClass,
                $auditProperties,
                actor: $actor
            );
        });

        return to_route('academic-classes.index')
            ->with('success', 'Academic class deleted successfully.');
    }
}
