<?php

namespace App\Exports\Concerns;

trait AddsInstitutionContactColumns
{
    /**
     * Add optional institution contacts to columns D and E.
     *
     * Existing report rows and columns A-C are preserved.
     *
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<string, mixed>  $branding
     * @return array<int, array<int, mixed>>
     */
    protected function addInstitutionContactColumns(
        array $rows,
        array $branding
    ): array {
        $contacts = [
            'Institution Email' => $branding['institution_email'] ?? null,
            'Institution Phone' => $branding['institution_phone'] ?? null,
            'Institution Address' => $branding['institution_address'] ?? null,
        ];

        $rowIndex = 0;

        foreach ($contacts as $label => $value) {
            if ($value === null || trim((string) $value) === '') {
                continue;
            }

            $row = $rows[$rowIndex] ?? [];

            // Preserve existing values and explicitly fill A-C.
            for ($column = 0; $column < 3; $column++) {
                if (! array_key_exists($column, $row)) {
                    $row[$column] = '';
                }
            }

            // Add the contact label and value in D and E.
            $row[3] = $label;
            $row[4] = (string) $value;

            // Normalize to a contiguous, zero-indexed row.
            ksort($row);

            $rows[$rowIndex] = array_values($row);

            $rowIndex++;
        }

        return $rows;
    }
}
