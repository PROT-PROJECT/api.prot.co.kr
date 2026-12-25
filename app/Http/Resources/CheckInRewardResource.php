<?php

namespace App\Http\Resources;

use App\Enums\PointReason;
use App\Enums\XpReason;
use App\Models\Center;
use App\Models\PointHistory;
use App\Models\User;
use App\Services\MemberGrowth;
use App\Services\PointWallet;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class CheckInRewardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->resource['user'];
        $center = $this->resource['center'];

        $today = today();
        $growth = MemberGrowth::of($user, $today, $center->id);
        $nextBonus = $growth->getNextBonus();
        $isPointEnabled = $center->isPointEnabled();

        return [
            'xp' => $growth->xp,
            'this_week_attendance_count' => $growth->thisWeekAttendanceCount,
            'is_this_week_achieved' => $growth->isThisWeekAchieved() ? 1 : 0,
            'streak_weeks' => $growth->streakWeeks,
            'today_reward' => $this->getTodayReward($user, $center, $today),
            'this_week_bonus' => $this->getThisWeekBonus($user, $center, $today),
            'next_bonus_weeks' => $nextBonus['weeks'],
            'next_bonus_progress_weeks' => $nextBonus['progress_weeks'],
            'next_bonus_xp' => MemberGrowth::STREAK_BONUS_XP[$nextBonus['weeks']],
            'next_bonus_point' => $isPointEnabled ? PointHistory::STREAK_BONUS_POINT[$nextBonus['weeks']] : 0,
            'is_point_enabled' => $isPointEnabled ? 1 : 0,
            'point_balance' => (new PointWallet($user->id, $center->id))->getBalance($today),
        ];
    }

    private function getTodayReward(User $user, Center $center, Carbon $today): ?array
    {
        $xpHistories = MemberGrowth::getRewardHistories($user, $today, $today, MemberGrowth::REWARD_REASONS);

        if (!$xpHistories->contains('reason', XpReason::CHECK_IN)) {
            return null;
        }

        $pointHistories = $this->getRewardPointHistories($user, $center, $today, $today);
        $bonusWeeks = MemberGrowth::findBonusWeeks($xpHistories);

        return [
            'check_in_xp' => (int) $xpHistories->where('reason', XpReason::CHECK_IN)->sum('xp'),
            'check_in_point' => (int) $pointHistories->where('reason', PointReason::CHECK_IN)->sum('point'),
            'bonus_weeks' => $bonusWeeks,
            'bonus_xp' => (int) $xpHistories->where('reason', '!=', XpReason::CHECK_IN)->sum('xp'),
            'bonus_point' => (int) $pointHistories->where('reason', '!=', PointReason::CHECK_IN)->sum('point'),
        ];
    }

    private function getThisWeekBonus(User $user, Center $center, Carbon $today): ?array
    {
        $monday = $today->copy()->startOfWeek(Carbon::MONDAY);
        $xpHistories = MemberGrowth::getRewardHistories($user, $monday, $today, MemberGrowth::STREAK_BONUS_REASONS);
        $bonusWeeks = MemberGrowth::findBonusWeeks($xpHistories);

        if ($bonusWeeks === null) {
            return null;
        }

        $pointHistories = $this->getRewardPointHistories($user, $center, $monday, $today);

        return [
            'weeks' => $bonusWeeks,
            'xp' => (int) $xpHistories->sum('xp'),
            'point' => (int) $pointHistories->where('reason', '!=', PointReason::CHECK_IN)->sum('point'),
        ];
    }

    private function getRewardPointHistories(User $user, Center $center, Carbon $from, Carbon $to): Collection
    {
        return PointHistory::query()
            ->whereOwnedBy($user->id, $center->id)
            ->whereIn('reason', [PointReason::CHECK_IN, ...PointHistory::STREAK_BONUS_REASONS])
            ->whereWithinDays('created_at', $from->toDateString(), $to->toDateString())
            ->get();
    }
}
