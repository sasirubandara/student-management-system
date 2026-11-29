<?php

use App\Models\AcademicTerm;
use App\Models\Examination;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('has nullable examination scheduling columns', function (): void {
    expect(Schema::hasColumns('examinations', [
        'academic_term_id',
        'start_time',
        'end_time',
    ]))->toBeTrue();
});

it('preserves examinations without scheduling details', function (): void {
    $examination = Examination::factory()->create();

    expect($examination->fresh())
        ->academic_term_id->toBeNull()
        ->start_time->toBeNull()
        ->end_time->toBeNull();
});

it('associates an examination with an academic term', function (): void {
    $term = AcademicTerm::factory()->create();

    $examination = Examination::factory()->create([
        'academic_term_id' => $term->id,
        'exam_date' => $term->start_date->toDateString(),
        'start_time' => '09:00:00',
        'end_time' => '11:00:00',
    ]);

    $saved = $examination->fresh();

    expect($saved->academic_term_id)->toBe($term->id)
        ->and($saved->academicTerm)->not->toBeNull()
        ->and($saved->academicTerm->id)->toBe($term->id)
        ->and($saved->start_time)->toBe('09:00:00')
        ->and($saved->end_time)->toBe('11:00:00');
});
