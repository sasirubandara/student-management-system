<?php

namespace Database\Factories;

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\TeachingAssignment;
use App\Models\TimetableEntry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<TimetableEntry>
 */
class TimetableEntryFactory extends Factory
{
    protected $model = TimetableEntry::class;

    public function definition(): array
    {
        return [
            'day_of_week' => fake()->numberBetween(1, 5),
            'start_time' => '08:00:00',
            'end_time' => '08:45:00',
            'created_by' => null,
        ];
    }

    protected function getRawAttributes(?Model $parent): array
    {
        $attributes = parent::getRawAttributes($parent);

        $hasTerm = array_key_exists(
            'academic_term_id',
            $attributes
        );

        $hasAssignment = array_key_exists(
            'teaching_assignment_id',
            $attributes
        );

        if ($hasTerm && $hasAssignment) {
            return $attributes;
        }

        if ($hasAssignment) {
            $attributes['academic_term_id'] = function (
                array $attributes
            ): int {
                $assignment = TeachingAssignment::query()
                    ->with('academicClass')
                    ->findOrFail(
                        $attributes['teaching_assignment_id']
                    );

                return $this->resolveAcademicTerm(
                    (int) $assignment->academicClass->academic_year
                )->id;
            };

            return $attributes;
        }

        if (! $hasTerm) {
            $attributes['academic_term_id'] = AcademicTerm::factory();
        }

        $attributes['teaching_assignment_id'] = function (
            array $attributes
        ): int {
            $term = AcademicTerm::query()
                ->with('academicYear')
                ->findOrFail($attributes['academic_term_id']);

            return TeachingAssignment::factory()->create([
                'academic_class_id' => AcademicClass::factory()->state([
                    'academic_year' => $term->academicYear->year,
                ]),
            ])->id;
        };

        return $attributes;
    }

    private function resolveAcademicTerm(int $yearNumber): AcademicTerm
    {
        $year = AcademicYear::query()->firstOrCreate(
            [
                'year' => $yearNumber,
            ],
            [
                'name' => 'Academic Year '.$yearNumber,
                'start_date' => $yearNumber.'-01-01',
                'end_date' => $yearNumber.'-12-31',
            ]
        );

        $term = $year->terms()
            ->orderBy('term_number')
            ->first();

        if ($term !== null) {
            return $term;
        }

        return AcademicTerm::factory()->create([
            'academic_year_id' => $year->id,
        ]);
    }
}
