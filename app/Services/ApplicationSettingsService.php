<?php

namespace App\Services;

use App\Models\ApplicationSetting;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ApplicationSettingsService
{
    public const CACHE_KEY = 'application_settings';

    public const CACHE_TTL = 3600;

    /**
     * Retrieve or initialize the application settings record.
     */
    public function getRecord(): ApplicationSetting
    {
        return ApplicationSetting::query()->firstOrCreate(
            ['id' => ApplicationSetting::SETTINGS_ID],
            ApplicationSetting::defaults()
        );
    }

    /**
     * Retrieve all supported application settings.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        // Transactional reads must see local writes without publishing them to other requests.
        if (DB::transactionLevel() > 0) {
            return $this->readSettings();
        }

        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn (): array => $this->readSettings());
    }

    private function readSettings(): array
    {
        return $this->getRecord()->only(array_keys(ApplicationSetting::defaults()));
    }

    /**
     * Retrieve an individual application setting.
     */
    public function get(
        string $key,
        mixed $default = null
    ): mixed {
        return $this->all()[$key] ?? $default;
    }

    /**
     * Update the supported application settings.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(
        array $attributes,
        ?User $actor = null
    ): ApplicationSetting {
        $allowedKeys = array_keys(
            ApplicationSetting::defaults()
        );

        $this->getRecord();

        $settings = DB::transaction(function () use (
            $attributes,
            $allowedKeys,
            $actor
        ): ApplicationSetting {
            $settings = ApplicationSetting::query()
                ->whereKey(ApplicationSetting::SETTINGS_ID)
                ->lockForUpdate()
                ->firstOrFail();

            $before = $settings->only($allowedKeys);

            $settings->fill(
                Arr::only($attributes, $allowedKeys)
            );

            if (! $settings->save()) {
                throw new RuntimeException('Application settings were not saved.');
            }

            $after = $settings->refresh()->only($allowedKeys);

            $properties = $this->auditProperties($before, $after);

            if ($actor !== null && $properties !== []) {
                app(AuditLogger::class)->record(
                    event: 'application_settings.updated',
                    auditable: $settings,
                    properties: $properties,
                    actor: $actor
                );
            }

            return $settings;
        });

        if (DB::transactionLevel() > 0) {
            DB::afterCommit(function (): void {
                $this->clearCache();
            });
        } else {
            $this->clearCache();
        }

        return $settings;
    }

    /**
     * Keep contact values out of audit history, including when a field is cleared.
     */
    private function auditProperties(array $before, array $after): array
    {
        $properties = [];

        foreach ($before as $key => $old) {
            if ($old === $after[$key]) {
                continue;
            }

            if (in_array($key, ApplicationSetting::CONTACT_FIELDS, true)) {
                $properties['changed_contact_fields'][] = $key;

                continue;
            }

            $properties['changes'][$key] = [
                'old' => $old,
                'new' => $after[$key],
            ];
        }

        return $properties;
    }

    /**
     * Invalidate the cached application settings.
     */
    public function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
