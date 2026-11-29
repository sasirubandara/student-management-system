<?php

namespace App\Http\Controllers;

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\Examination;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ExaminationTimetableController extends Controller
{
    /**
     * Display a class-based examination timetable.
     */
    public function show(
        Request $request,
        AcademicClass $academicClass
    ): View {
        Gate::authorize('viewAny', Examination::class);

        $terms = AcademicTerm::query()
            ->whereHas('academicYear', function ($query) use (
                $academicClass
            ): void {
                $query->where(
                    'year',
                    $academicClass->academic_year
                );
            })
            ->with('academicYear')
            ->orderBy('start_date')
            ->orderBy('term_number')
            ->get();

        $validated = $request->validate([
            'academic_term_id' => [
                'nullable',
                'integer',
                Rule::in($terms->pluck('id')->all()),
            ],
        ]);

        $termId = $validated['academic_term_id'] ?? null;

        $examinations = Examination::query()
            ->whereHas(
                'teachingAssignment',
                fn ($query) => $query->where(
                    'academic_class_id',
                    $academicClass->id
                )
            )
            ->whereNotNull('academic_term_id')
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->when(
                $termId !== null,
                fn ($query) => $query->where(
                    'academic_term_id',
                    $termId
                )
            )
            ->with([
                'academicTerm.academicYear',
                'teachingAssignment.subject',
                'teachingAssignment.teacher',
            ])
            ->orderBy('exam_date')
            ->orderBy('start_time')
            ->orderBy('id')
            ->get();

        return view('examinations.timetable', [
            'academicClass' => $academicClass,
            'terms' => $terms,
            'termId' => $termId,
            'examinations' => $examinations,
        ]);
    }
}
