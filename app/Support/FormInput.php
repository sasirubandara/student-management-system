<?php

namespace App\Support;

class FormInput
{
    /**
     * Retrieve previously submitted scalar form input safely.
     */
    public static function scalar(
        string $key,
        mixed $default = null
    ): string|int|float|bool|null {
        $value = old($key, $default);

        if (is_scalar($value) || $value === null) {
            return $value;
        }

        return is_scalar($default)
            ? $default
            : null;
    }

    /**
     * Retrieve previously submitted scalar selection values.
     *
     * @return array<int, string|int|float|bool>
     */
    public static function selection(
        string $key,
        array $default = []
    ): array {
        $value = old($key, $default);

        if (! is_array($value)) {
            return [];
        }

        return array_values(
            array_filter(
                $value,
                static fn (mixed $item): bool => is_scalar($item)
            )
        );
    }
}
