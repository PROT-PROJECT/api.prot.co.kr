<?php

namespace App\Traits;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

trait HasScheduledTime
{
    public function scopeOverlapping(Builder $query, string $startedAt, string $endedAt): void
    {
        $query->where($query->qualifyColumn('scheduled_started_at'), '<', $endedAt)
            ->where($query->qualifyColumn('scheduled_ended_at'), '>', $startedAt);
    }

    public static function isStartPassed(string $startedAt): bool
    {
        return Carbon::parse($startedAt)->lte(now());
    }

    public function hasScheduledStartPassed(): bool
    {
        return self::isStartPassed($this->scheduled_started_at);
    }

    public function scopeWhereStartNotPassed(Builder $query): void
    {
        $query->where($query->qualifyColumn('scheduled_started_at'), '>', now()->format('Y-m-d H:i:s'));
    }
}
