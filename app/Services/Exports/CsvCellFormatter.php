<?php

namespace App\Services\Exports;

class CsvCellFormatter
{
    /**
     * Format a text cell for spreadsheet-compatible CSV exports.
     */
    public function text(mixed $value): string
    {
        $value = (string) ($value ?? '');

        if (preg_match('/^[\x00-\x20]*[=+\-@]/u', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * Preserve ordinary international telephone formatting.
     */
    public function phone(mixed $value): string
    {
        $value = (string) ($value ?? '');

        if (preg_match('/^\+[0-9][0-9 ().-]*$/D', $value) === 1) {
            return $value;
        }

        return $this->text($value);
    }
}
