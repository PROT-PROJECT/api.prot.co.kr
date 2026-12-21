<?php

namespace App\Traits;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

trait FiltersByDays
{
    public function scopeWhereWithinDays(Builder $query, string $column, ?string $startedOn, ?string $endedOn): void
    {
        $column = $query->qualifyColumn($column);

        if ($startedOn !== null) {
            $query->where($column, '>=', Carbon::parse($startedOn)->startOfDay()->format('Y-m-d H:i:s'));
        }

        if ($endedOn !== null) {
            $query->where($column, '<=', Carbon::parse($endedOn)->endOfDay()->format('Y-m-d H:i:s'));
        }
    }
}
