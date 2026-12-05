<?php

namespace Database\Factories;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<AcademicTerm>
 */
class AcademicTermFactory extends Factory
{
    protected $model = AcademicTerm::class;

    public function definition(): array
    {
        return [
            'academic_year_id' => AcademicYear::factory(),

            'name' => 'Term 1',

            'term_number' => 1,

            'start_date' => function (array $attributes): string {
                $year = AcademicYear::query()
                    ->findOrFail($attributes['academic_year_id']);

                return $year->start_date->toDateString();
            },

            'end_date' => function (array $attributes): string {
                $year = AcademicYear::query()
                    ->findOrFail($attributes['academic_year_id']);

                $startDate = Carbon::parse($attributes['start_date']);

                $endDate = $startDate->copy()
                    ->addMonthsNoOverflow(3)
                    ->subDay();

                return $endDate->min($year->end_date)
                    ->toDateString();
            },
        ];
    }
}
