<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

class SelfDriveBookingShortcuts
{
    /** Applies to the caller's existing resource query so ownership/other filters stay scoped. */
    public static function apply(Builder $query, string $shortcut): Builder
    {
        $at = now(config('app.timezone'));
        $column = fn (string $name): string => $query->getModel()->qualifyColumn($name);
        if ($shortcut === 'today') {
            return $query->where($column('start_datetime'), '>=', $at->copy()->startOfDay())
                ->where($column('start_datetime'), '<', $at->copy()->addDay()->startOfDay());
        }
        if (!in_array($shortcut, ['upcoming', 'running'], true)) return $query;
        foreach (['status', 'booking_status'] as $key) {
            $field = $column($key);
            $query->where(fn (Builder $q): Builder => $q->whereNull($field)
                ->orWhereNotIn($field, ['completed','returned','cancelled','canceled','cancel','rejected','refunded','failed']));
        }
        return $shortcut === 'upcoming'
            ? $query->where($column('start_datetime'), '>', $at)
            : $query->where($column('start_datetime'), '<=', $at)->where($column('end_datetime'), '>', $at);
    }
}
