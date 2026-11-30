<?php

namespace App\Services\Reports;

use App\Services\ApplicationSettingsService;
use App\Services\DateFormattingService;
use Carbon\CarbonImmutable;
use DateTimeInterface;

class ReportPresentationService
{
    public function __construct(
        private readonly ApplicationSettingsService $settings,
        private readonly DateFormattingService $dates
    ) {}

    /**
     * Return institution information for report presentation.
     *
     * @return array<string, string|null>
     */
    public function branding(): array
    {
        return [
            'institution_name' => (string) $this->settings->get(
                'institution_name',
                config('app.name')
            ),
            'institution_email' => $this->settings->get(
                'institution_email'
            ),
            'institution_phone' => $this->settings->get(
                'institution_phone'
            ),
            'institution_address' => $this->settings->get(
                'institution_address'
            ),
        ];
    }

    /**
     * Format a calendar date without timezone conversion.
     */
    public function date(?DateTimeInterface $date): string
    {
        return $this->dates->date($date);
    }

    /**
     * Format a timestamp in the configured timezone.
     */
    public function dateTime(?DateTimeInterface $timestamp): string
    {
        return $this->dates->dateTime($timestamp);
    }

    /**
     * Format date labels for display without changing query filters.
     *
     * @param  array<string, string>  $labels
     * @return array<string, string>
     */
    public function filterLabels(array $labels): array
    {
        foreach (['start_date', 'end_date'] as $key) {
            $value = $labels[$key] ?? null;

            if ($value === null || $value === '' || $value === 'Any') {
                continue;
            }

            $labels[$key] = $this->date(
                CarbonImmutable::parse($value, 'UTC')
            );
        }

        return $labels;
    }

    /**
     * Return presentation metadata shared by report exports.
     *
     * @return array<string, mixed>
     */
    public function metadata(
        ?DateTimeInterface $generatedAt = null
    ): array {
        return [
            'branding' => $this->branding(),
            'generated_at' => $this->dateTime(
                $generatedAt ?? now()
            ),
        ];
    }
}
