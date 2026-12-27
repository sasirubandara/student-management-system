<?php

use App\Models\ApplicationSetting;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\ApplicationSettingsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->integrityAdmin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    $this->integrityService = app(ApplicationSettingsService::class);
    $this->integrityService->clearCache();
    $this->integrityOriginal = [
        'institution_name' => 'Original Academy',
        'institution_email' => 'office@example.org',
        'institution_phone' => '0112345678',
        'institution_address' => '12 Example Road',
        'current_academic_year' => 2027,
        'timezone' => 'Asia/Colombo',
        'date_format' => 'd/m/Y',
    ];
    $this->integrityService->update($this->integrityOriginal);
    expect($this->integrityService->all())->toEqual($this->integrityOriginal);
    Cache::put('settings_integrity_unrelated', 'preserved', 60);
});

afterEach(function (): void {
    Cache::forget('settings_integrity_unrelated');
    $this->integrityService->clearCache();
});

function assertOriginalSettingsIntegrity(ApplicationSettingsService $service, array $original): void
{
    $record = ApplicationSetting::query()->findOrFail(ApplicationSetting::SETTINGS_ID);

    expect($record->only(array_keys($original)))->toBe($original)
        ->and(AuditLog::query()->where('event', 'application_settings.updated')->count())->toBe(0)
        ->and($service->all())->toEqual($original)
        ->and(Cache::get('settings_integrity_unrelated'))->toBe('preserved');
}

it('rejects a cancelled settings write before any success audit is attempted', function (array $changes): void {
    $cancelled = false;
    $auditAttempted = false;

    ApplicationSetting::updating(function (ApplicationSetting $settings) use (&$cancelled, $changes): bool {
        if ($settings->isDirty(array_keys($changes))) {
            $cancelled = true;

            return false;
        }

        return true;
    });

    AuditLog::creating(function (AuditLog $entry) use (&$auditAttempted): void {
        if ($entry->event === 'application_settings.updated') {
            $auditAttempted = true;
        }
    });

    $response = $this->actingAs($this->integrityAdmin)
        ->patch(route('settings.update'), [...$this->integrityOriginal, ...$changes]);

    expect($cancelled)->toBeTrue()
        ->and($auditAttempted)->toBeFalse();
    assertOriginalSettingsIntegrity($this->integrityService, $this->integrityOriginal);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with([
    'ordinary setting' => [['institution_name' => 'Updated Academy']],
    'contact removal' => [['institution_email' => null]],
    'mixed update' => [['current_academic_year' => 2028, 'institution_phone' => '0113456789']],
]);

it('rolls back an already written settings change when its audit cannot complete', function (string $stage): void {
    $observed = false;
    $listener = function (AuditLog $entry) use (&$observed, $stage): bool {
        if ($entry->event !== 'application_settings.updated') {
            return true;
        }

        $settings = ApplicationSetting::query()->findOrFail(ApplicationSetting::SETTINGS_ID);
        $observed = $settings->current_academic_year === 2028 && $settings->institution_email === null;

        if ($stage === 'created') {
            throw new RuntimeException('Simulated failure after settings audit insertion.');
        }

        return false;
    };

    if ($stage === 'creating') {
        AuditLog::creating($listener);
    } else {
        AuditLog::created($listener);
    }

    $response = $this->actingAs($this->integrityAdmin)->patch(route('settings.update'), [
        ...$this->integrityOriginal,
        'current_academic_year' => 2028,
        'institution_email' => null,
    ]);

    expect($observed)->toBeTrue();
    assertOriginalSettingsIntegrity($this->integrityService, $this->integrityOriginal);
    $response->assertStatus(500)->assertSessionMissing('success');
})->with(['creating', 'created']);

it('restores settings and audit consistency after an outer rollback', function (bool $readInside): void {
    $service = $this->integrityService;
    $admin = $this->integrityAdmin;
    $level = DB::transactionLevel();

    DB::beginTransaction();

    try {
        $service->update(['institution_name' => 'Uncommitted Academy'], $admin);

        expect(ApplicationSetting::query()->findOrFail(ApplicationSetting::SETTINGS_ID)->institution_name)
            ->toBe('Uncommitted Academy')
            ->and(AuditLog::query()->where('event', 'application_settings.updated')->count())->toBe(1);

        if ($readInside) {
            expect($service->get('institution_name'))->toBe('Uncommitted Academy');
        }
    } finally {
        DB::rollBack($level);
    }

    expect(DB::transactionLevel())->toBe($level);
    assertOriginalSettingsIntegrity($service, $this->integrityOriginal);
    expect(Cache::get(ApplicationSettingsService::CACHE_KEY)['institution_name'] ?? null)
        ->not->toBe('Uncommitted Academy');
})->with(['without intermediate read' => [false], 'with intermediate read' => [true]]);

it('attributes one minimized mixed settings event to the explicit administrator', function (): void {
    $this->actingAs(User::factory()->create(['role' => User::ROLE_STAFF]));
    $changes = ['institution_email' => null, 'current_academic_year' => 2028];
    $settings = $this->integrityService->update($changes, $this->integrityAdmin);
    $entry = AuditLog::query()->where('event', 'application_settings.updated')->sole();

    expect($settings->refresh()->only(array_keys($changes)))->toBe($changes)
        ->and($this->integrityService->all())->toEqual([...$this->integrityOriginal, ...$changes])
        ->and($entry->user_id)->toBe($this->integrityAdmin->id)
        ->and($entry->auditable_type)->toBe($settings->getMorphClass())
        ->and($entry->auditable_id)->toBe($settings->getKey())
        ->and($entry->properties)->toEqual([
            'changes' => ['current_academic_year' => ['old' => 2027, 'new' => 2028]],
            'changed_contact_fields' => ['institution_email'],
        ]);
});

it('does not report a transition for identical settings', function (): void {
    $this->integrityService->update($this->integrityOriginal, $this->integrityAdmin);

    assertOriginalSettingsIntegrity($this->integrityService, $this->integrityOriginal);
});
