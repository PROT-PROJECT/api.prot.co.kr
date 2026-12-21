<?php

namespace App\Models;

use App\Services\CenterAppStats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Support\Facades\Cache;

class CenterAppUsage extends BaseModel
{
    use MassPrunable;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function prunable(): Builder
    {
        return static::query()->where('used_on', '<', CenterAppStats::getPruneBefore()->toDateString());
    }

    public static function record(User $user, int $centerId, string $platform): void
    {
        $usedOn = today()->toDateString();
        $cacheKey = "center-app-usage:{$centerId}:{$user->id}:{$platform}";

        if (Cache::get($cacheKey) === $usedOn) {
            return;
        }

        $centerUserId = CenterUser::query()
            ->where('center_id', $centerId)
            ->where('user_id', $user->id)
            ->whereHas('center', fn (Builder $centerQuery) => $centerQuery->withoutTrashed()->whereUsable())
            ->value('id');

        if ($centerUserId === null) {
            return;
        }

        static::query()->insertOrIgnore([
            'center_id' => $centerId,
            'center_user_id' => $centerUserId,
            'platform' => $platform,
            'used_on' => $usedOn,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Cache::put($cacheKey, $usedOn, today()->endOfDay());
    }
}
