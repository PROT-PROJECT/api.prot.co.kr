<?php

namespace App\Services;

use App\Enums\PointReason;
use App\Enums\XpReason;
use App\Models\Center;
use App\Models\CheckIn;
use App\Models\PointHistory;
use App\Models\User;
use App\Models\XpHistory;
use Carbon\Carbon;

class AttendanceReward
{
    const RETURN_ABSENT_DAYS = 14;

    public function __construct(
        public readonly int $checkInXp,
        public readonly ?int $bonusWeeks,
        public readonly int $bonusXp,
        public readonly bool $isPointEnabled,
        public readonly int $checkInPoint,
        public readonly int $bonusPoint,
        public readonly int $previousXp,
        public readonly int $xp,
        public readonly ?int $pointBalance,
        public readonly bool $isFirstCheckIn,
        public readonly bool $isReturn,
    ) {
    }

    public static function grant(User $user, Center $center, CheckIn $checkIn): static
    {
        $today = Carbon::parse($checkIn->checked_in_on);
        $previousXp = (int) $user->xpHistories()->sum('xp');
        $isPointEnabled = $center->isPointEnabled();
        $wallet = new PointWallet($user->id, $center->id);

        if (MemberGrowth::getRewardHistories($user, $today, $today, [XpReason::CHECK_IN])->isNotEmpty()) {
            return new static(0, null, 0, $isPointEnabled, 0, 0, $previousXp, $previousXp, $isPointEnabled ? $wallet->getBalance($today) : null, false, false);
        }

        $dates = MemberGrowth::getAttendanceDates($user->id, $center->id);
        $previousDate = $dates->filter(fn (string $date) => $date < $today->toDateString())->last();
        $bonusWeeks = MemberGrowth::countStreak($dates, $today)['today_bonus_weeks'];

        if ($bonusWeeks !== null && MemberGrowth::getRewardHistories($user, $today->copy()->startOfWeek(Carbon::MONDAY), $today, MemberGrowth::STREAK_BONUS_REASONS)->isNotEmpty()) {
            $bonusWeeks = null;
        }

        $bonusXp = $bonusWeeks === null ? 0 : MemberGrowth::STREAK_BONUS_XP[$bonusWeeks];
        $rewards = [[XpReason::CHECK_IN, PointReason::CHECK_IN, MemberGrowth::CHECK_IN_XP, PointHistory::CHECK_IN_POINT]];

        if ($bonusWeeks !== null) {
            $rewards[] = [MemberGrowth::STREAK_BONUS_REASONS[$bonusWeeks], PointHistory::STREAK_BONUS_REASONS[$bonusWeeks], $bonusXp, PointHistory::STREAK_BONUS_POINT[$bonusWeeks]];
        }

        foreach ($rewards as [$xpReason, $pointReason, $xp, $point]) {
            XpHistory::query()->create([
                'user_id' => $user->id,
                'reason' => $xpReason,
                'xp' => $xp,
                'check_in_id' => $checkIn->id,
                'earned_on' => $today->toDateString(),
            ]);

            if ($isPointEnabled) {
                $wallet->earn($pointReason, $point, ['check_in_id' => $checkIn->id]);
            }
        }

        $xp = $previousXp + MemberGrowth::CHECK_IN_XP + $bonusXp;

        return new static(
            MemberGrowth::CHECK_IN_XP,
            $bonusWeeks,
            $bonusXp,
            $isPointEnabled,
            $isPointEnabled ? PointHistory::CHECK_IN_POINT : 0,
            $isPointEnabled && $bonusWeeks !== null ? PointHistory::STREAK_BONUS_POINT[$bonusWeeks] : 0,
            $previousXp,
            $xp,
            $isPointEnabled ? $wallet->getBalance($today) : null,
            $previousXp === 0,
            $previousDate !== null && (int) Carbon::parse($previousDate)->diffInDays($today) - 1 >= self::RETURN_ABSENT_DAYS,
        );
    }

    public function isRewarded(): bool
    {
        return $this->checkInXp > 0;
    }

    public function getNewTitle(): ?string
    {
        $title = MemberGrowth::findTitle($this->xp);

        return $title !== MemberGrowth::findTitle($this->previousXp) ? $title : null;
    }
}
