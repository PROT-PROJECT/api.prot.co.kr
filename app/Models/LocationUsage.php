<?php

namespace App\Models;

use App\Utils\AuthUtils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;

class LocationUsage extends BaseModel
{
    use MassPrunable;

    const KEEP_MONTHS = 6;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function record(string $type, ?float $latitude): void
    {
        $account = $latitude === null ? null : AuthUtils::getAccount();

        if ($account === null) {
            return;
        }

        $locationUsage = new static(['type' => $type]);
        $locationUsage->account()->associate($account);
        $locationUsage->save();
    }

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subMonthsNoOverflow(self::KEEP_MONTHS));
    }

    public function account()
    {
        return $this->morphTo()->withTrashed();
    }
}
