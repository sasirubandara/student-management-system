<?php

use App\Models\AcademicClass;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Examination;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeExaminationClassTimetableContext(): array
{
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $staff = User::factory()->create([
        'role' => User::ROLE_STAFF,
    ]);

    $year = AcademicYear::factory()->create([
        'year' => 2027,
        'name' => 'Academic Year 2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
    ]);

    $term = AcademicTerm::factory()->create([
        'academic_year_id' => $year->id,
        'start_date' => '2027-01-01',
        'end_date' => '2027-03-31',
    ]);

    $academicClass = AcademicClass::factory()->create([
        'academic_year' => 2027,
    ]);

    $assignment = TeachingAssignment::factory()->create([
        'academic_class_id' => $academicClass->id,
    ]);

    return compact(
        'admin',
        'staff',
        'year',
        'term',
        'academicClass',
        'assignment'
    );
}

function makeClassTimetableExamination(
    array $context,
    array $attributes = []
): Examination {
    return Examination::factory()->create(array_replace([
        'teaching_assignment_id' => $context['assignment']->id,
        'academic_term_id' => $context['term']->id,
        'created_by' => $context['admin']->id,
        'exam_date' => '2027-02-10',
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
    ], $attributes));
}

it('allows administrators to view a class examination timetable', function (): void {
    $context = makeExaminationClassTimetableContext();

    makeClassTimetableExamination($context, [
        'title' => 'Mathematics Examination',
    ]);

    $this->actingAs($context['admin'])
        ->get(route(
            'examinations.classes.timetable',
            $context['academicClass']
        ))
        ->assertOk()
        ->assertSee('Examination Timetable')
        ->assertSee('Mathematics Examination');
});

it('allows staff users to view a class examination timetable', function (): void {
    $context = makeExaminationClassTimetableContext();

    $this->actingAs($context['staff'])
        ->get(route(
            'examinations.classes.timetable',
            $context['academicClass']
        ))
        ->assertOk();
});

it('requires authentication to view examination timetables', function (): void {
    $context = makeExaminationClassTimetableContext();

    // Feature tests authenticate a user globally in tests/Pest.php.
    auth()->logout();

    $this->get(route(
        'examinations.classes.timetable',
        $context['academicClass']
    ))->assertRedirect(route('login'));
});

it('excludes examinations belonging to other classes', function (): void {
    $context = makeExaminationClassTimetableContext();

    makeClassTimetableExamination($context, [
        'title' => 'Included Examination',
    ]);

    $otherClass = AcademicClass::factory()->create([
        'academic_year' => 2027,
    ]);

    $otherAssignment = TeachingAssignment::factory()->create([
        'academic_class_id' => $otherClass->id,
    ]);

    makeClassTimetableExamination($context, [
        'teaching_assignment_id' => $otherAssignment->id,
        'title' => 'Excluded Examination',
    ]);

    $this->actingAs($context['admin'])
        ->get(route(
            'examinations.classes.timetable',
            $context['academicClass']
        ))
        ->assertOk()
        ->assertSee('Included Examination')
        ->assertDontSee('Excluded Examination');
});

it('filters the timetable by academic term', function (): void {
    $context = makeExaminationClassTimetableContext();

    makeClassTimetableExamination($context, [
        'title' => 'First Term Examination',
    ]);

    $secondTerm = AcademicTerm::factory()->create([
        'academic_year_id' => $context['year']->id,
        'name' => 'Term 2',
        'term_number' => 2,
        'start_date' => '2027-04-01',
        'end_date' => '2027-06-30',
    ]);

    makeClassTimetableExamination($context, [
        'academic_term_id' => $secondTerm->id,
        'exam_date' => '2027-05-10',
        'title' => 'Second Term Examination',
    ]);

    $this->actingAs($context['admin'])
        ->get(route(
            'examinations.classes.timetable',
            [
                'academicClass' => $context['academicClass'],
                'academic_term_id' => $context['term']->id,
            ]
        ))
        ->assertOk()
        ->assertSee('First Term Examination')
        ->assertDontSee('Second Term Examination');
});

it('rejects an academic term belonging to another year', function (): void {
    $context = makeExaminationClassTimetableContext();

    $otherYear = AcademicYear::factory()->create([
        'year' => 2028,
        'name' => 'Academic Year 2028',
        'start_date' => '2028-01-01',
        'end_date' => '2028-12-31',
    ]);

    $otherTerm = AcademicTerm::factory()->create([
        'academic_year_id' => $otherYear->id,
        'start_date' => '2028-01-01',
        'end_date' => '2028-03-31',
    ]);

    $this->actingAs($context['admin'])
        ->get(route(
            'examinations.classes.timetable',
            [
                'academicClass' => $context['academicClass'],
                'academic_term_id' => $otherTerm->id,
            ]
        ))
        ->assertSessionHasErrors('academic_term_id');
});

it('excludes unscheduled examinations from the timetable', function (): void {
    $context = makeExaminationClassTimetableContext();

    makeClassTimetableExamination($context, [
        'title' => 'Scheduled Examination',
    ]);

    makeClassTimetableExamination($context, [
        'title' => 'Legacy Examination',
        'academic_term_id' => null,
        'start_time' => null,
        'end_time' => null,
    ]);

    $this->actingAs($context['admin'])
        ->get(route(
            'examinations.classes.timetable',
            $context['academicClass']
        ))
        ->assertOk()
        ->assertSee('Scheduled Examination')
        ->assertDontSee('Legacy Examination');
});
