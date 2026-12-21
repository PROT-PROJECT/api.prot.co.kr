<?php

namespace App\Models;

use App\Services\CenterAppStats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;

class AppInstallClick extends BaseModel
{
    use MassPrunable;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', CenterAppStats::getPruneBefore()->format('Y-m-d H:i:s'));
    }

    public function center()
    {
        return $this->belongsTo(Center::class);
    }
}
