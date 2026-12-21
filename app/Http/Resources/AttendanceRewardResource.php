<?php

namespace App\Http\Resources;

use App\Services\AttendanceReward;
use App\Services\MemberGrowth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceRewardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $reward = $this->resource;
        $newTitle = $reward->getNewTitle();
        $title = MemberGrowth::findTitle($reward->xp);
        $nextTitle = MemberGrowth::findNextTitle($reward->xp);
        $goalTitle = MemberGrowth::findGoalTitle($reward->xp);

        return [
            'is_rewarded' => $reward->isRewarded() ? 1 : 0,
            'check_in_xp' => $reward->checkInXp,
            'bonus_weeks' => $reward->bonusWeeks,
            'bonus_xp' => $reward->bonusXp,
            'is_point_enabled' => $reward->isPointEnabled ? 1 : 0,
            'check_in_point' => $reward->checkInPoint,
            'bonus_point' => $reward->bonusPoint,
            'point_balance' => $reward->pointBalance,
            'previous_xp' => $reward->previousXp,
            'xp' => $reward->xp,
            'is_first_check_in' => $reward->isFirstCheckIn ? 1 : 0,
            'is_return' => $reward->isReturn ? 1 : 0,
            'new_title' => $newTitle,
            'title' => $title,
            'title_xp' => $title === null ? null : MemberGrowth::getThreshold($title),
            'next_title' => $nextTitle,
            'next_title_xp' => $nextTitle === null ? null : MemberGrowth::getThreshold($nextTitle),
            'goal_title' => $goalTitle,
            'remaining_check_ins' => MemberGrowth::countRemainingCheckIns($reward->xp),
            'earned_title_count' => MemberGrowth::countEarnedTitles($reward->xp),
            'title_count' => count(MemberGrowth::TITLES),
        ];
    }
}
