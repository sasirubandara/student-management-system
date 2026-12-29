<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\AcademicClassResource;
use App\Models\AcademicClass;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AcademicClassApiController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', AcademicClass::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => [
                'nullable',
                Rule::in([
                    AcademicClass::STATUS_ACTIVE,
                    AcademicClass::STATUS_INACTIVE,
                ]),
            ],
            'academic_year' => [
                'sometimes',
                'integer',
                'between:2000,2100',
            ],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $search = trim($validated['search'] ?? '');

        $classes = AcademicClass::query()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = "%{$search}%";

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('name', 'like', $term)
                        ->orWhere('code', 'like', $term);
                });
            })
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where(
                    'status',
                    $validated['status']
                )
            )
            ->when(
                isset($validated['academic_year']),
                fn (Builder $query) => $query->where(
                    'academic_year',
                    $validated['academic_year']
                )
            )
            ->orderBy('id')
            ->paginate($validated['per_page'] ?? 15, ['id', 'name', 'code', 'grade_level', 'academic_year', 'status'])
            ->withQueryString();

        return AcademicClassResource::collection($classes);
    }
}
