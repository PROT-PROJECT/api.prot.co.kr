<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Models\Center;
use App\Services\CenterAppStats;

class CenterAppStatController extends ApiController
{
    public function show()
    {
        $center = $this->getCurrentCenterOrFail();

        $periods = collect(CenterAppStats::PERIOD_DAYS)->map(function (int $days) use ($center) {
            $centerStat = CenterAppStats::addCountColumns(Center::query()->whereKey($center->id), $days)->firstOrFail();

            return [
                'days' => $days,
                'app_member_count' => CenterAppStats::limitMemberCount((int) $centerStat->app_member_count),
                'install_click_count' => (int) $centerStat->install_click_count,
            ];
        });

        return $this->success(['periods' => $periods]);
    }
}
