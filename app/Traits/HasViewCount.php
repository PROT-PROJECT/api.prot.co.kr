<?php

namespace App\Traits;

use Illuminate\Support\Facades\Cache;

trait HasViewCount
{
    public function countView(string $ip): void
    {
        $key = implode(':', ['site-view', $this->getTable(), $this->getKey(), $ip, today()->toDateString()]);

        if (Cache::add($key, 1, now()->addDay())) {
            static::withoutTimestamps(fn () => $this->increment('view_count'));
        }
    }
}
