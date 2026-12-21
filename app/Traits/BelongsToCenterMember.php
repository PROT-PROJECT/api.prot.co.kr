<?php

namespace App\Traits;

use App\Models\CenterUser;
use Illuminate\Database\Eloquent\Builder;

trait BelongsToCenterMember
{
    public function scopeWhereCenterMember(Builder $query): void
    {
        $query->whereExists(CenterUser::query()
            ->whereColumn('center_users.user_id', $query->qualifyColumn('user_id'))
            ->whereColumn('center_users.center_id', $query->qualifyColumn('center_id')));
    }
}
