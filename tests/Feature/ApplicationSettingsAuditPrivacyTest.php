<?php

use App\Models\ApplicationSetting;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\ApplicationSettingsService;
use App\Services\AuditLogger;

beforeEach(function (): void {
    $this->settingsService = app(ApplicationSettingsService::class);
    $this->settingsService->clearCache();
    $this->settingsAdmin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->originalSettings = [
        'institution_name' => 'Example Academy',
        'institution_email' => 'office@example.org',
        'institution_phone' => '0112345678',
        'institution_address' => '12 Example Road',
        'current_academic_year' => 2027,
        'timezone' => 'Asia/Colombo',
        'date_format' => 'd/m/Y',
    ];

    $this->settingsService->update($this->originalSettings);
});

afterEach(function (): void {
    $this->settingsService->clearCache();
});

it('audits only the contact field name when a value is added, replaced or cleared', function (
    string $field,
    ?string $before,
    ?string $after
): void {
    $this->settingsService->update([$field => $before]);
    expect($this->settingsService->all()[$field])->toBe($before);

    $this->actingAs($this->settingsAdmin)
        ->patch(route('settings.update'), [...$this->originalSettings, $field => $after])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.edit'));

    $settings = ApplicationSetting::query()->findOrFail(ApplicationSetting::SETTINGS_ID);
    $entry = AuditLog::query()->where('event', 'application_settings.updated')->sole();

    expect($settings->getAttribute($field))->toBe($after)
        ->and($this->settingsService->all()[$field])->toBe($after)
        ->and($entry->user_id)->toBe($this->settingsAdmin->id)
        ->and($entry->auditable_type)->toBe($settings->getMorphClass())
        ->and($entry->auditable_id)->toBe($settings->getKey())
        ->and($entry->ip_address)->toBeNull()
        ->and($entry->user_agent)->toBeNull()
        ->and($entry->properties)->toBe(['changed_contact_fields' => [$field]]);
})->with([
    'add email' => ['institution_email', null, 'new@example.org'],
    'replace email' => ['institution_email', 'office@example.org', 'new@example.org'],
    'clear email' => ['institution_email', 'office@example.org', null],
    'add phone' => ['institution_phone', null, '0113456789'],
    'replace phone' => ['institution_phone', '0112345678', '0113456789'],
    'clear phone' => ['institution_phone', '0112345678', null],
    'add address' => ['institution_address', null, '34 Example Lane'],
    'replace address' => ['institution_address', '12 Example Road', '34 Example Lane'],
    'clear address' => ['institution_address', '12 Example Road', null],
]);

it('separates contact field names from ordinary settings history in one attributed event', function (): void {
    $this->actingAs(User::factory()->create(['role' => User::ROLE_STAFF]));
    $updates = [
        'institution_address' => null,
        'institution_name' => 'Updated Academy',
        'institution_phone' => '0113456789',
        'institution_email' => 'new@example.org',
        'current_academic_year' => 2028,
    ];

    $this->settingsService->update($updates, $this->settingsAdmin);

    $this->assertDatabaseHas('application_settings', ['id' => ApplicationSetting::SETTINGS_ID, ...$updates]);
    $entry = AuditLog::query()->where('event', 'application_settings.updated')->sole();

    expect($entry->user_id)->toBe($this->settingsAdmin->id)
        ->and($entry->properties)->toEqual([
            'changes' => [
                'institution_name' => ['old' => 'Example Academy', 'new' => 'Updated Academy'],
                'current_academic_year' => ['old' => 2027, 'new' => 2028],
            ],
            'changed_contact_fields' => ['institution_email', 'institution_phone', 'institution_address'],
        ]);
});

it('omits unchanged contacts from ordinary settings history', function (): void {
    $this->settingsService->update([
        ...$this->originalSettings,
        'date_format' => 'Y-m-d',
        'timezone' => 'UTC',
    ], $this->settingsAdmin);

    $entry = AuditLog::query()->where('event', 'application_settings.updated')->sole();

    expect($entry->properties)->toEqual([
        'changes' => [
            'timezone' => ['old' => 'Asia/Colombo', 'new' => 'UTC'],
            'date_format' => ['old' => 'd/m/Y', 'new' => 'Y-m-d'],
        ],
    ]);
});

it('does not audit a contact update that changes nothing', function (): void {
    $this->settingsService->update($this->originalSettings, $this->settingsAdmin);

    $this->assertDatabaseMissing('audit_logs', ['event' => 'application_settings.updated']);
});

it('leaves contacts and audit history unchanged after invalid input', function (): void {
    $this->actingAs($this->settingsAdmin)
        ->from(route('settings.edit'))
        ->patch(route('settings.update'), [
            ...$this->originalSettings,
            'institution_email' => 'invalid-email',
            'institution_phone' => null,
        ])
        ->assertSessionHasErrors('institution_email');

    $this->assertDatabaseHas('application_settings', $this->originalSettings);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'application_settings.updated']);
});

it('rolls back contact-only updates when the audit write fails', function (): void {
    $before = $this->settingsService->all();

    $this->mock(AuditLogger::class)
        ->shouldReceive('record')
        ->once()
        ->andThrow(new RuntimeException('Settings audit failed.'));

    expect(fn () => $this->settingsService->update([
        'institution_email' => 'new@example.org',
        'institution_phone' => null,
        'institution_address' => '34 Example Lane',
    ], $this->settingsAdmin))->toThrow(RuntimeException::class, 'Settings audit failed.');

    $this->assertDatabaseHas('application_settings', $this->originalSettings);
    expect($this->settingsService->all())->toBe($before);
    $this->assertDatabaseMissing('audit_logs', ['event' => 'application_settings.updated']);
});
