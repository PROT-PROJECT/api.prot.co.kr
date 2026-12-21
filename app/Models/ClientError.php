<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;

class ClientError extends BaseModel
{
    use MassPrunable;

    const KEEP_MONTHS = 3;

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subMonthsNoOverflow(self::KEEP_MONTHS));
    }

    public function account()
    {
        return $this->morphTo();
    }
}
