<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TeacherResource;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TeacherApiController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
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
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $search = trim($validated['search'] ?? '');

        $teachers = Teacher::query()
            ->when(
                $search !== '',
                function (Builder $query) use ($search): void {
                    $term = "%{$search}%";

                    $query->where(
                        function (Builder $query) use ($term): void {
                            $query->where('teacher_number', 'like', $term)
                                ->orWhere('first_name', 'like', $term)
                                ->orWhere('last_name', 'like', $term);
                        }
                    );
                }
            )
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where(
                    'status',
                    $validated['status']
                )
            )
            ->orderBy('id')
            ->paginate($validated['per_page'] ?? 15, ['id', 'teacher_number', 'first_name', 'last_name', 'status'])
            ->withQueryString();

        return TeacherResource::collection($teachers);
    }
}
