<?php

namespace App\Support;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class CalendarDateRange
{
    /**
     * Preserve inclusive calendar-day filtering while allowing indexed range scans
     * on canonical SQL date and datetime values.
     */
    public static function where(Builder|QueryBuilder $query, string $column, string $operator, mixed $date): Builder|QueryBuilder
    {
        if (! is_string($date) || ! preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)) {
            return $query->whereDate($column, $operator, $date);
        }

        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($day === false || $day->format('Y-m-d') !== $date || $date < '1000-01-01' || $date === '9999-12-31') {
            return $query->whereDate($column, $operator, $date);
        }

        return match ($operator) {
            '>=' => $query->where($column, '>=', $date),
            '<=' => $query->where($column, '<', $day->modify('+1 day')->format('Y-m-d')),
            default => $query->whereDate($column, $operator, $date),
        };
    }
}
