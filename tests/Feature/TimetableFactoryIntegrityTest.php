<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\TeachingAssignment;
use App\Models\TimetableEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('generates academic term dates within the parent academic year', function (): void {
    $year = AcademicYear::factory()->create([
        'year' => 2045,
        'name' => 'Academic Year 2045',
        'start_date' => '2045-01-01',
        'end_date' => '2045-12-31',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
    ]);

    expect($term->academic_year_id)->toBe($year->id)
        ->and($term->start_date->gte($year->start_date))->toBeTrue()
        ->and($term->end_date->lte($year->end_date))->toBeTrue()
        ->and($term->start_date->lte($term->end_date))->toBeTrue();
});

it('generates valid dates for an automatically created academic year', function (): void {
    $term = AcademicTerm::factory()->create();

    $year = $term->academicYear;

    expect($term->start_date->gte($year->start_date))->toBeTrue()
        ->and($term->end_date->lte($year->end_date))->toBeTrue()
        ->and($term->start_date->lte($term->end_date))->toBeTrue();
});

it('supports academic years that span two calendar years', function (): void {
    $year = AcademicYear::factory()->create([
        'year' => 2045,
        'name' => 'Academic Year 2045-2046',
        'start_date' => '2045-09-01',
        'end_date' => '2046-07-31',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
    ]);

    expect($term->start_date->gte($year->start_date))->toBeTrue()
        ->and($term->end_date->lte($year->end_date))->toBeTrue()
        ->and($term->start_date->lte($term->end_date))->toBeTrue();
});

it('preserves explicitly supplied academic term dates', function (): void {
    $year = AcademicYear::factory()->create([
        'year' => 2045,
        'name' => 'Academic Year 2045',
        'start_date' => '2045-01-01',
        'end_date' => '2045-12-31',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'name' => 'Custom Term',
        'term_number' => 2,
        'start_date' => '2045-05-01',
        'end_date' => '2045-08-31',
    ]);

    expect($term->academic_year_id)->toBe($year->id)
        ->and($term->name)->toBe('Custom Term')
        ->and($term->term_number)->toBe(2)
        ->and($term->start_date->toDateString())->toBe('2045-05-01')
        ->and($term->end_date->toDateString())->toBe('2045-08-31');
});

it('generates timetable entries with consistent academic years by default', function (): void {
    $entry = TimetableEntry::factory()->create();

    $year = $entry->academicTerm->academicYear;
    $class = $entry->teachingAssignment->academicClass;

    expect((int) $class->academic_year)->toBe($year->year);
});

it('generates multiple timetable entries with consistent academic years', function (): void {
    $entries = TimetableEntry::factory()->count(5)->create();

    expect($entries)->toHaveCount(5);

    foreach ($entries as $entry) {
        $year = $entry->academicTerm->academicYear;
        $class = $entry->teachingAssignment->academicClass;

        expect((int) $class->academic_year)->toBe($year->year);
    }
});

it('preserves an explicit academic term and aligns the generated class year', function (): void {
    $year = AcademicYear::factory()->create([
        'year' => 2045,
        'name' => 'Academic Year 2045',
        'start_date' => '2045-01-01',
        'end_date' => '2045-12-31',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'start_date' => '2045-01-01',
        'end_date' => '2045-03-31',
    ]);

    $entry = TimetableEntry::factory()->create([
        'academic_term_id' => $term->id,
    ]);

    expect($entry->academic_term_id)->toBe($term->id)
        ->and((int) $entry->teachingAssignment->academicClass->academic_year)
        ->toBe($year->year);
});

it('preserves an explicit teaching assignment and resolves a compatible academic term', function (): void {
    $class = AcademicClass::factory()->create([
        'academic_year' => 2045,
    ]);

    $assignment = TeachingAssignment::factory()->create([
        'academic_class_id' => $class->id,
    ]);

    $entry = TimetableEntry::factory()->create([
        'teaching_assignment_id' => $assignment->id,
    ]);

    expect($entry->teaching_assignment_id)->toBe($assignment->id)
        ->and($entry->academicTerm->academicYear->year)->toBe(2045)
        ->and((int) $class->fresh()->academic_year)->toBe(2045);
});

it('preserves explicitly supplied inconsistent relationships for negative tests', function (): void {
    $year = AcademicYear::factory()->create([
        'year' => 2045,
        'name' => 'Academic Year 2045',
        'start_date' => '2045-01-01',
        'end_date' => '2045-12-31',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'start_date' => '2045-01-01',
        'end_date' => '2045-03-31',
    ]);

    $class = AcademicClass::factory()->create([
        'academic_year' => 2046,
    ]);

    $assignment = TeachingAssignment::factory()->create([
        'academic_class_id' => $class->id,
    ]);

    $entry = TimetableEntry::factory()->create([
        'academic_term_id' => $term->id,
        'teaching_assignment_id' => $assignment->id,
    ]);

    expect($entry->academic_term_id)->toBe($term->id)
        ->and($entry->teaching_assignment_id)->toBe($assignment->id)
        ->and($entry->academicTerm->academicYear->year)->toBe(2045)
        ->and((int) $class->fresh()->academic_year)->toBe(2046);
});

it('preserves explicitly supplied timetable attributes', function (): void {
    $entry = TimetableEntry::factory()->create([
        'day_of_week' => 3,
        'start_time' => '10:00:00',
        'end_time' => '11:00:00',
    ]);

    expect($entry->day_of_week)->toBe(3)
        ->and($entry->start_time)->toBe('10:00:00')
        ->and($entry->end_time)->toBe('11:00:00');
});

it('caps default term dates at the end of a short academic year', function (): void {
    $year = AcademicYear::factory()->create([
        'year' => 2045,
        'name' => 'Short Academic Year 2045',
        'start_date' => '2045-01-01',
        'end_date' => '2045-02-15',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
    ]);

    expect($term->start_date->toDateString())
        ->toBe('2045-01-01')
        ->and($term->end_date->toDateString())
        ->toBe('2045-02-15');
});

it('reuses an existing academic year and term for an explicit teaching assignment', function (): void {
    $year = AcademicYear::factory()->create([
        'year' => 2045,
        'name' => 'Academic Year 2045',
        'start_date' => '2045-01-01',
        'end_date' => '2045-12-31',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
    ]);

    $class = AcademicClass::factory()->create([
        'academic_year' => 2045,
    ]);

    $assignment = TeachingAssignment::factory()->create([
        'academic_class_id' => $class->id,
    ]);

    $yearCount = AcademicYear::count();
    $termCount = AcademicTerm::count();

    $entry = TimetableEntry::factory()->create([
        'teaching_assignment_id' => $assignment->id,
    ]);

    expect($entry->academic_term_id)->toBe($term->id)
        ->and($entry->teaching_assignment_id)->toBe($assignment->id)
        ->and(AcademicYear::count())->toBe($yearCount)
        ->and(AcademicTerm::count())->toBe($termCount);
});

it('supports nested academic term factory overrides', function (): void {
    $year = AcademicYear::factory()->create([
        'year' => 2045,
        'name' => 'Academic Year 2045',
        'start_date' => '2045-01-01',
        'end_date' => '2045-12-31',
    ]);

    $entry = TimetableEntry::factory()->create([
        'academic_term_id' => AcademicTerm::factory()->state([
            'academic_year_id' => $year->id,
        ]),
    ]);

    expect($entry->academicTerm->academic_year_id)->toBe($year->id)
        ->and((int) $entry->teachingAssignment->academicClass->academic_year)
        ->toBe(2045);
});

it('supports nested teaching assignment factory overrides', function (): void {
    $entry = TimetableEntry::factory()->create([
        'teaching_assignment_id' => TeachingAssignment::factory()->state([
            'academic_class_id' => AcademicClass::factory()->state([
                'academic_year' => 2045,
            ]),
        ]),
    ]);

    expect((int) $entry->teachingAssignment->academicClass->academic_year)
        ->toBe(2045)
        ->and($entry->academicTerm->academicYear->year)
        ->toBe(2045);
});

it('supports explicitly supplied relationships through factory association methods', function (): void {
    $year = AcademicYear::factory()->create([
        'year' => 2045,
        'name' => 'Academic Year 2045',
        'start_date' => '2045-01-01',
        'end_date' => '2045-12-31',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
    ]);

    $entry = TimetableEntry::factory()
        ->for($term, 'academicTerm')
        ->create();

    expect($entry->academic_term_id)->toBe($term->id)
        ->and((int) $entry->teachingAssignment->academicClass->academic_year)
        ->toBe(2045);
});
