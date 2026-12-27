<?php

use App\Models\ApplicationSetting;
use App\Services\ApplicationSettingsService;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->originalSettingsConnection = DB::getDefaultConnection();
    Cache::forget(ApplicationSettingsService::CACHE_KEY);
});

// RefreshDatabase wraps the default connection in a transaction. Cache tests need real autocommit.
function useIsolatedSettingsCacheDatabase(): void
{
    config(['database.connections.settings_cache_test' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]]);

    DB::setDefaultConnection('settings_cache_test');
    // The test transaction manager treats level one as committed. This connection has no wrapper.
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    $migration = require database_path('migrations/2026_11_17_143905_create_application_settings_table.php');
    $migration->up();

    expect(DB::transactionLevel())->toBe(0);
}

afterEach(function (): void {
    if (DB::getDefaultConnection() === 'settings_cache_test') {
        DB::setDefaultConnection($this->originalSettingsConnection);
        DB::purge('settings_cache_test');
    }

    Cache::forget(ApplicationSettingsService::CACHE_KEY);
});

it('initializes the application settings record', function (): void {
    $service = app(ApplicationSettingsService::class);

    $settings = $service->getRecord();

    expect($settings->id)
        ->toBe(ApplicationSetting::SETTINGS_ID);

    expect($settings->institution_name)
        ->toBe('Student Management System');

    expect($settings->current_academic_year)
        ->toBe(now()->year);

    $this->assertDatabaseCount('application_settings', 1);
});

it('does not create duplicate application settings records', function (): void {
    $service = app(ApplicationSettingsService::class);

    $first = $service->getRecord();
    $second = $service->getRecord();

    expect($first->id)->toBe($second->id);

    $this->assertDatabaseCount('application_settings', 1);
});

it('retrieves all supported application settings', function (): void {
    $service = app(ApplicationSettingsService::class);

    $settings = $service->all();

    expect($settings)
        ->toHaveKey('institution_name', 'Student Management System')
        ->toHaveKey('current_academic_year', now()->year)
        ->toHaveKey('timezone', config('app.timezone', 'UTC'))
        ->toHaveKey('date_format', 'Y-m-d');

    expect($settings)
        ->not->toHaveKey('id')
        ->not->toHaveKey('created_at')
        ->not->toHaveKey('updated_at');
});

it('retrieves individual application settings', function (): void {
    $service = app(ApplicationSettingsService::class);

    expect($service->get('institution_name'))
        ->toBe('Student Management System');

    expect($service->get('current_academic_year'))
        ->toBe(now()->year);
});

it('returns a fallback for unknown application settings', function (): void {
    $service = app(ApplicationSettingsService::class);

    expect($service->get('unknown_setting', 'fallback'))
        ->toBe('fallback');

    expect($service->get('unknown_setting'))
        ->toBeNull();
});

it('caches application settings', function (): void {
    useIsolatedSettingsCacheDatabase();
    $service = app(ApplicationSettingsService::class);

    $settings = $service->all();

    expect(Cache::has(ApplicationSettingsService::CACHE_KEY))
        ->toBeTrue();

    expect(Cache::get(ApplicationSettingsService::CACHE_KEY))
        ->toBe($settings);
});

it('uses cached application settings until the cache is cleared', function (): void {
    useIsolatedSettingsCacheDatabase();
    $service = app(ApplicationSettingsService::class);

    $service->all();

    ApplicationSetting::query()
        ->whereKey(ApplicationSetting::SETTINGS_ID)
        ->update([
            'institution_name' => 'Updated Academy',
        ]);

    expect($service->get('institution_name'))
        ->toBe('Student Management System');

    $service->clearCache();

    expect($service->get('institution_name'))
        ->toBe('Updated Academy');
});

it('updates application settings successfully', function (): void {
    $service = app(ApplicationSettingsService::class);

    $settings = $service->update([
        'institution_name' => 'Example Academy',
        'institution_email' => 'office@example.org',
        'institution_phone' => '0112345678',
        'institution_address' => 'Example Address',
        'current_academic_year' => 2027,
        'timezone' => 'Asia/Colombo',
        'date_format' => 'd/m/Y',
    ]);

    expect($settings->institution_name)
        ->toBe('Example Academy');

    expect($settings->current_academic_year)
        ->toBe(2027);

    $this->assertDatabaseHas('application_settings', [
        'id' => ApplicationSetting::SETTINGS_ID,
        'institution_name' => 'Example Academy',
        'institution_email' => 'office@example.org',
        'institution_phone' => '0112345678',
        'institution_address' => 'Example Address',
        'current_academic_year' => 2027,
        'timezone' => 'Asia/Colombo',
        'date_format' => 'd/m/Y',
    ]);
});

it('invalidates cached settings after an update', function (): void {
    useIsolatedSettingsCacheDatabase();
    $service = app(ApplicationSettingsService::class);

    expect($service->get('institution_name'))
        ->toBe('Student Management System');

    expect(Cache::has(ApplicationSettingsService::CACHE_KEY))
        ->toBeTrue();

    $service->update([
        'institution_name' => 'Updated Institution',
    ]);

    expect(Cache::has(ApplicationSettingsService::CACHE_KEY))
        ->toBeFalse();

    expect($service->get('institution_name'))
        ->toBe('Updated Institution');
});

it('ignores unsupported attributes when updating settings', function (): void {
    $service = app(ApplicationSettingsService::class);

    $settings = $service->update([
        'id' => 999,
        'institution_name' => 'Example Academy',
        'unsupported_setting' => 'ignored',
    ]);

    expect($settings->id)
        ->toBe(ApplicationSetting::SETTINGS_ID);

    expect($settings->institution_name)
        ->toBe('Example Academy');

    $this->assertDatabaseCount('application_settings', 1);

    $this->assertDatabaseMissing('application_settings', [
        'id' => 999,
    ]);
});

it('supports partial application settings updates', function (): void {
    $service = app(ApplicationSettingsService::class);

    $service->update([
        'institution_name' => 'Example Academy',
        'timezone' => 'Asia/Colombo',
    ]);

    $service->update([
        'current_academic_year' => 2027,
    ]);

    $settings = $service->all();

    expect($settings)
        ->toHaveKey('institution_name', 'Example Academy')
        ->toHaveKey('timezone', 'Asia/Colombo')
        ->toHaveKey('current_academic_year', 2027);
});

it('keeps a warm shared cache isolated from uncommitted settings reads', function (): void {
    useIsolatedSettingsCacheDatabase();
    $service = app(ApplicationSettingsService::class);
    $original = $service->all();

    DB::beginTransaction();

    try {
        ApplicationSetting::query()->whereKey(ApplicationSetting::SETTINGS_ID)->update([
            'institution_name' => 'Uncommitted Academy',
        ]);

        expect($service->get('institution_name'))->toBe('Uncommitted Academy')
            ->and(Cache::get(ApplicationSettingsService::CACHE_KEY))->toBe($original);

        $service->clearCache();

        expect($service->get('institution_name'))->toBe('Uncommitted Academy')
            ->and(Cache::has(ApplicationSettingsService::CACHE_KEY))->toBeFalse();
    } finally {
        DB::rollBack();
    }

    expect($service->all())->toBe($original)
        ->and(Cache::get(ApplicationSettingsService::CACHE_KEY))->toBe($original);
});

it('invalidates the shared settings cache only after the outer transaction commits', function (): void {
    useIsolatedSettingsCacheDatabase();
    $service = app(ApplicationSettingsService::class);
    $original = $service->all();

    DB::transaction(function () use ($service, $original): void {
        $service->update(['institution_name' => 'Committed Academy']);

        expect($service->get('institution_name'))->toBe('Committed Academy')
            ->and(Cache::get(ApplicationSettingsService::CACHE_KEY))->toBe($original);
    });

    expect(Cache::has(ApplicationSettingsService::CACHE_KEY))->toBeFalse();
    expect($service->get('institution_name'))->toBe('Committed Academy')
        ->and(Cache::get(ApplicationSettingsService::CACHE_KEY)['institution_name'])->toBe('Committed Academy');
});
