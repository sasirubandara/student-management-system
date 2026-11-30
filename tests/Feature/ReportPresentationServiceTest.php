<?php

use App\Services\ApplicationSettingsService;
use App\Services\Reports\ReportPresentationService;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    app(ApplicationSettingsService::class)->clearCache();
});

afterEach(function (): void {
    app(ApplicationSettingsService::class)->clearCache();
});

it('provides configured institution branding', function (): void {
    app(ApplicationSettingsService::class)->update([
        'institution_name' => 'Example Academy',
        'institution_email' => 'office@example.test',
        'institution_phone' => '+94 11 234 5678',
        'institution_address' => 'Colombo, Sri Lanka',
    ]);

    $branding = app(ReportPresentationService::class)
        ->branding();

    expect($branding)->toBe([
        'institution_name' => 'Example Academy',
        'institution_email' => 'office@example.test',
        'institution_phone' => '+94 11 234 5678',
        'institution_address' => 'Colombo, Sri Lanka',
    ]);
});

it('supports optional institution contact information', function (): void {
    app(ApplicationSettingsService::class)->update([
        'institution_name' => 'Example Academy',
        'institution_email' => null,
        'institution_phone' => null,
        'institution_address' => null,
    ]);

    $branding = app(ReportPresentationService::class)
        ->branding();

    expect($branding['institution_name'])
        ->toBe('Example Academy');

    expect($branding['institution_email'])->toBeNull();
    expect($branding['institution_phone'])->toBeNull();
    expect($branding['institution_address'])->toBeNull();
});

it('formats report dates using application preferences', function (): void {
    app(ApplicationSettingsService::class)->update([
        'date_format' => 'd/m/Y',
    ]);

    $date = CarbonImmutable::parse(
        '2027-01-15',
        'UTC'
    );

    $formatted = app(ReportPresentationService::class)
        ->date($date);

    expect($formatted)->toBe('15/01/2027');
});

it('formats report timestamps in the configured timezone', function (): void {
    app(ApplicationSettingsService::class)->update([
        'timezone' => 'Asia/Colombo',
        'date_format' => 'd/m/Y',
    ]);

    $timestamp = CarbonImmutable::parse(
        '2027-01-15 10:00:00',
        'UTC'
    );

    $metadata = app(ReportPresentationService::class)
        ->metadata($timestamp);

    expect($metadata['generated_at'])
        ->toBe('15/01/2027 15:30');
});

it('does not shift calendar dates when the timezone changes', function (): void {
    app(ApplicationSettingsService::class)->update([
        'timezone' => 'America/New_York',
        'date_format' => 'Y-m-d',
    ]);

    $date = CarbonImmutable::parse(
        '2027-01-15 00:00:00',
        'UTC'
    );

    expect(
        app(ReportPresentationService::class)->date($date)
    )->toBe('2027-01-15');
});

it('includes branding and generation time in report metadata', function (): void {
    app(ApplicationSettingsService::class)->update([
        'institution_name' => 'Example Academy',
        'timezone' => 'UTC',
        'date_format' => 'Y-m-d',
    ]);

    $timestamp = CarbonImmutable::parse(
        '2027-01-15 10:00:00',
        'UTC'
    );

    $metadata = app(ReportPresentationService::class)
        ->metadata($timestamp);

    expect($metadata)
        ->toHaveKeys(['branding', 'generated_at']);

    expect($metadata['branding']['institution_name'])
        ->toBe('Example Academy');

    expect($metadata['generated_at'])
        ->toBe('2027-01-15 10:00');
});

it('formats validated report filter date labels', function (): void {
    app(ApplicationSettingsService::class)->update([
        'date_format' => 'd/m/Y',
    ]);

    $labels = [
        'academic_class' => 'Grade 10 A',
        'subject' => 'Mathematics',
        'start_date' => '2027-01-15',
        'end_date' => '2027-02-20',
    ];

    $formatted = app(ReportPresentationService::class)
        ->filterLabels($labels);

    expect($formatted)->toBe([
        'academic_class' => 'Grade 10 A',
        'subject' => 'Mathematics',
        'start_date' => '15/01/2027',
        'end_date' => '20/02/2027',
    ]);

    expect($labels['start_date'])->toBe('2027-01-15');
    expect($labels['end_date'])->toBe('2027-02-20');
});

it('preserves missing report filter labels', function (): void {
    app(ApplicationSettingsService::class)->update([
        'date_format' => 'd/m/Y',
    ]);

    $labels = [
        'academic_class' => 'All Classes',
        'subject' => 'All Subjects',
        'start_date' => 'Any',
        'end_date' => 'Any',
    ];

    expect(
        app(ReportPresentationService::class)
            ->filterLabels($labels)
    )->toBe($labels);
});

it('does not shift filter dates when the timezone changes', function (): void {
    app(ApplicationSettingsService::class)->update([
        'timezone' => 'America/New_York',
        'date_format' => 'd/m/Y',
    ]);

    $labels = [
        'start_date' => '2027-01-15',
        'end_date' => '2027-01-20',
    ];

    $formatted = app(ReportPresentationService::class)
        ->filterLabels($labels);

    expect($formatted['start_date'])->toBe('15/01/2027');
    expect($formatted['end_date'])->toBe('20/01/2027');
});
