<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\ApplicationSettingsService;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->historyAdmin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->actingAs($this->historyAdmin);
});

function seedLegacyAuditEntry(string $event, array $properties): AuditLog
{
    // Write a historical fixture independently of the current event restrictions.
    return AuditLog::create([
        'event' => $event,
        'properties' => $properties,
        'ip_address' => '192.0.2.79',
        'user_agent' => 'SyntheticLegacyClient/1.0',
        'created_at' => now()->subYears(2),
    ]);
}

function rawAuditHistoryRow(AuditLog $entry): array
{
    return (array) DB::table('audit_logs')->where('id', $entry->getKey())->firstOrFail();
}

it('keeps legacy rows intact through administrator reads and a new write of the same event', function (
    string $event,
    array $legacy,
    array $expected
): void {
    $old = seedLegacyAuditEntry($event, $legacy);
    $before = rawAuditHistoryRow($old);

    $this->get(route('audit-logs.index', ['event' => $event]))
        ->assertOk()
        ->assertViewHas('auditLogs', fn ($logs) => $logs->getCollection()->contains($old));
    $this->get(route('audit-logs.show', $old))->assertOk()->assertSee($event);
    expect(rawAuditHistoryRow($old))->toBe($before);

    $new = app(AuditLogger::class)->record($event, properties: $old->refresh()->properties);

    expect($new->refresh()->getKey())->not->toBe($old->getKey())
        ->and($new->user_id)->toBe($this->historyAdmin->id)
        ->and($new->ip_address)->toBeNull()
        ->and($new->user_agent)->toBeNull()
        ->and($new->properties)->toEqual($expected)
        ->and(AuditLog::query()->where('event', $event)->count())->toBe(2)
        ->and(rawAuditHistoryRow($old))->toBe($before);
})->with([
    'student' => ['student.updated', [
        'changed_fields' => ['email'], 'changes' => ['email' => ['old' => 'legacy@example.org']],
    ], ['changed_fields' => ['email']]],
    'teacher' => ['teacher.updated', [
        'changed_fields' => ['phone'], 'snapshot' => ['phone' => '0112345678'],
    ], ['changed_fields' => ['phone']]],
    'result' => ['examination.result_updated', [
        'examination_id' => 7, 'student_enrollment_id' => 12, 'changed_fields' => ['remarks'],
        'changes' => ['remarks' => ['old' => 'Original comment', 'new' => 'Revised comment']],
    ], ['examination_id' => 7, 'student_enrollment_id' => 12, 'changed_fields' => ['remarks']]],
    'attendance' => ['attendance.record_updated', [
        'changed_fields' => ['status'], 'remarks' => 'Confidential note',
        'changes' => ['status' => ['old' => 'absent', 'new' => 'present']],
    ], ['changed_fields' => ['status'], 'changes' => ['status' => ['old' => 'absent', 'new' => 'present']]]],
    'document' => ['student.document_uploaded', [
        'student_id' => 17, 'file_path' => 'students/17/private.pdf', 'category' => 'academic',
    ], ['student_id' => 17, 'category' => 'academic']],
    'CSV' => ['student.csv_export_requested', [
        'records_count' => 0, 'search_filter_applied' => true, 'search' => 'legacy@example.org',
    ], ['records_count' => 0, 'search_filter_applied' => true]],
    'report' => ['reports.export.generated', [
        'report_type' => 'attendance', 'format' => 'pdf', 'storage_path' => 'private/legacy.pdf',
    ], ['report_type' => 'attendance', 'format' => 'pdf']],
]);

it('minimizes legacy contact changes at the logger boundary while preserving the original row', function (
    string $field,
    string $oldValue,
    string $newValue
): void {
    $ordinary = ['institution_name' => ['old' => 'Original Academy', 'new' => 'Updated Academy']];
    $legacy = seedLegacyAuditEntry('application_settings.updated', [
        'changes' => [...$ordinary, $field => ['old' => $oldValue, 'new' => $newValue]],
    ]);
    $before = rawAuditHistoryRow($legacy);

    $new = app(AuditLogger::class)->record($legacy->event, properties: $legacy->refresh()->properties);

    expect(rawAuditHistoryRow($legacy))->toBe($before)
        ->and($new->refresh()->properties)->toEqual([
            'changes' => $ordinary,
            'changed_contact_fields' => [$field],
        ]);
})->with([
    'email' => ['institution_email', 'legacy@example.org', 'current@example.org'],
    'phone' => ['institution_phone', '0112345678', '0113456789'],
    'address' => ['institution_address', '12 Original Road', '34 Updated Lane'],
]);

it('accepts only recognized contact names and supported settings history from direct callers', function (
    array $properties,
    array $expected
): void {
    $entry = app(AuditLogger::class)->record('application_settings.updated', properties: $properties);

    expect($entry->refresh()->properties)->toEqual($expected);
})->with([
    'untrusted contact list' => [[
        'changed_contact_fields' => ['institution_email', 'private@example.org', ['phone' => 'private'], 'institution_email'],
        'snapshot' => ['institution_phone' => '0112345678'],
        'institution_address' => 'Private address',
    ], ['changed_contact_fields' => ['institution_email']]],
    'mixed formats' => [[
        'changed_contact_fields' => ['institution_email'],
        'changes' => [
            'institution_email' => ['old' => 'private@example.org', 'new' => null],
            'institution_phone' => ['old' => null, 'new' => '0112345678'],
            'timezone' => ['old' => 'UTC', 'new' => 'Asia/Colombo', 'notes' => 'Private'],
            'unknown_setting' => ['old' => 'Private', 'new' => 'Confidential'],
        ],
    ], [
        'changes' => ['timezone' => ['old' => 'UTC', 'new' => 'Asia/Colombo']],
        'changed_contact_fields' => ['institution_email', 'institution_phone'],
    ]],
    'malformed containers' => [[
        'changes' => 'private@example.org',
        'changed_contact_fields' => ['institution_address' => 'Private address'],
    ], []],
]);

it('preserves current settings history and earlier contact data in separate rows', function (): void {
    $service = app(ApplicationSettingsService::class);
    $settings = $service->update(['institution_email' => 'legacy@example.org', 'current_academic_year' => 2026]);
    $old = seedLegacyAuditEntry('application_settings.updated', [
        'changes' => ['institution_email' => ['old' => null, 'new' => 'legacy@example.org']],
    ]);
    $before = rawAuditHistoryRow($old);

    $service->update(['institution_email' => null, 'current_academic_year' => 2027], $this->historyAdmin);

    $new = AuditLog::query()->where('event', $old->event)->where('user_id', $this->historyAdmin->id)->sole();
    expect($settings->refresh()->institution_email)->toBeNull()
        ->and($new->auditable_id)->toBe($settings->getKey())
        ->and($new->properties)->toEqual([
            'changes' => ['current_academic_year' => ['old' => 2026, 'new' => 2027]],
            'changed_contact_fields' => ['institution_email'],
        ])
        ->and(rawAuditHistoryRow($old))->toBe($before);
});

it('preserves unrelated event metadata while applying the shared recursive sanitizer', function (
    string $event,
    array $safe
): void {
    $entry = app(AuditLogger::class)->record($event, properties: [
        ...$safe,
        'metadata' => ['api_key' => 'private', 'User-Agent' => 'Private client', 'count' => 0],
        'ip_address' => '192.0.2.79',
    ]);

    expect($entry->refresh()->properties)->toEqual([...$safe, 'metadata' => ['count' => 0]]);
})->with([
    'promotion' => ['student.promotion.created', [
        'student_id' => 12, 'source_enrollment_id' => 21, 'destination_enrollment_id' => 43, 'promotion_type' => 'promoted',
    ]],
    'attendance session' => ['attendance.session_created', [
        'changed_fields' => ['teaching_assignment_id', 'attendance_date', 'created_by'],
    ]],
    'examination' => ['examination.updated', [
        'changes' => ['maximum_marks' => ['old' => '80.00', 'new' => '100.00']], 'grades_recalculated' => 0,
    ]],
    'academic term' => ['academic_term.updated', ['academic_year_id' => 12, 'changed_fields' => ['name']]],
    'administrator' => ['user.status_updated', ['changes' => ['is_active' => ['old' => true, 'new' => false]]]],
    'class subject' => ['academic_class.subject_assigned', ['subject_id' => 18]],
]);
