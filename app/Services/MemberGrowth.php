<?php

namespace App\Services;

use App\Enums\MemberTitle;
use App\Enums\XpReason;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\User;
use App\Models\XpHistory;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class MemberGrowth
{
    const CHECK_IN_XP = 10;

    const WEEKLY_GOAL_DAYS = 3;

    const STREAK_BONUS_XP = [2 => 20, 4 => 50];

    const STREAK_CYCLE_WEEKS = 4;

    const STREAK_BONUS_REASONS = [2 => XpReason::STREAK_TWO_WEEKS, 4 => XpReason::STREAK_FOUR_WEEKS];

    const REWARD_REASONS = [XpReason::CHECK_IN, ...self::STREAK_BONUS_REASONS];

    const TITLES = [
        MemberTitle::STARTER => 10,
        MemberTitle::HELLINI => 30,
        MemberTitle::NOVICE => 70,
        MemberTitle::INTERMEDIATE => 200,
        MemberTitle::ADVANCED => 500,
        MemberTitle::MASTER => 1000,
        MemberTitle::HELLCHANG => 2000,
    ];

    const ESCAPE_TITLE = MemberTitle::NOVICE;

    const DEFAULT_REPRESENTATIVE_TITLE = MemberTitle::STARTER;

    public function __construct(
        public readonly int $xp,
        public readonly int $attendanceCount,
        public readonly int $thisWeekAttendanceCount,
        public readonly int $streakWeeks,
        public readonly ?int $todayXp,
    ) {
    }

    // centerId 를 주면 출석(누적, 이번 주, 연속)은 그 지점 것만 센다. 경험치와 칭호는 계정 단위
    public static function of(User $user, ?Carbon $today = null, ?int $centerId = null): static
    {
        $today ??= today();
        $dates = static::getAttendanceDates($user->id, $centerId)->filter(fn (string $date) => $date <= $today->toDateString());
        $streak = static::countStreak($dates, $today);

        $todayHistories = static::getRewardHistories($user, $today, $today, self::REWARD_REASONS);

        return new static(
            (int) $user->xp,
            $dates->count(),
            $streak['this_week_count'],
            $streak['streak_weeks'],
            $todayHistories->contains('reason', XpReason::CHECK_IN) ? (int) $todayHistories->sum('xp') : null,
        );
    }

    public static function getRewardHistories(User $user, Carbon $from, Carbon $to, array $reasons): Collection
    {
        return $user->xpHistories()
            ->whereBetween('earned_on', [$from->toDateString(), $to->toDateString()])
            ->whereIn('reason', $reasons)
            ->get();
    }

    public static function getRewardRows(int $userId, Collection $firstCheckIns, Collection $dates): Collection
    {
        return $firstCheckIns->flatMap(function ($checkIn) use ($userId, $dates) {
            $earnedOn = Carbon::parse($checkIn->checked_in_on);
            $earnedAt = Carbon::parse($checkIn->checked_in_at)->format('Y-m-d H:i:s');
            $bonusWeeks = static::countStreak($dates, $earnedOn)['today_bonus_weeks'];
            $rewards = [XpReason::CHECK_IN => self::CHECK_IN_XP];

            if ($bonusWeeks !== null) {
                $rewards[self::STREAK_BONUS_REASONS[$bonusWeeks]] = self::STREAK_BONUS_XP[$bonusWeeks];
            }

            return collect($rewards)->map(fn (int $xp, string $reason) => [
                'user_id' => $userId,
                'reason' => $reason,
                'xp' => $xp,
                'check_in_id' => $checkIn->id,
                'earned_on' => $earnedOn->toDateString(),
                'created_at' => $earnedAt,
                'updated_at' => $earnedAt,
            ])->values();
        });
    }

    public static function getAttendanceDates(int $userId, ?int $centerId = null): Collection
    {
        return CheckIn::query()
            ->whereIn('center_user_id', CenterUser::withTrashed()->where('user_id', $userId)
                ->when($centerId !== null, fn ($query) => $query->where('center_id', $centerId))->select('id'))
            ->pluck('checked_in_on')
            ->map(fn ($date) => Carbon::parse($date)->toDateString())
            ->unique()
            ->sort()
            ->values();
    }

    public static function countStreak(Collection $dates, Carbon $today): array
    {
        $todayDate = $today->toDateString();
        $attendanceDates = $dates->unique()->filter(fn (string $date) => $date <= $todayDate)->sort()->values();
        $currentWeek = $today->copy()->startOfWeek(Carbon::MONDAY);

        if ($attendanceDates->isEmpty()) {
            return ['streak_weeks' => 0, 'this_week_count' => 0, 'today_bonus_weeks' => null];
        }

        $datesByWeek = $attendanceDates->groupBy(fn (string $date) => Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString());

        $streakWeeks = 0;
        $todayBonusWeeks = null;
        $isCycleCompletedThisWeek = false;

        for ($week = Carbon::parse($attendanceDates->first())->startOfWeek(Carbon::MONDAY); $week->lte($currentWeek); $week->addWeek()) {
            $weekDates = $datesByWeek->get($week->toDateString(), collect())->values();
            $isCurrentWeek = $week->equalTo($currentWeek);

            if ($weekDates->count() < self::WEEKLY_GOAL_DAYS) {
                if (!$isCurrentWeek) {
                    $streakWeeks = 0;
                }

                continue;
            }

            $streakWeeks++;

            if (isset(self::STREAK_BONUS_XP[$streakWeeks]) && $weekDates->get(self::WEEKLY_GOAL_DAYS - 1) === $todayDate) {
                $todayBonusWeeks = $streakWeeks;
            }

            if ($streakWeeks === self::STREAK_CYCLE_WEEKS) {
                $isCycleCompletedThisWeek = $isCurrentWeek;
                $streakWeeks = 0;
            }
        }

        return [
            'streak_weeks' => $isCycleCompletedThisWeek ? self::STREAK_CYCLE_WEEKS : $streakWeeks,
            'this_week_count' => $datesByWeek->get($currentWeek->toDateString(), collect())->count(),
            'today_bonus_weeks' => $todayBonusWeeks,
        ];
    }

    public static function getThreshold(string $title): int
    {
        return self::TITLES[$title];
    }

    public static function findTitle(int $xp): ?string
    {
        return collect(self::TITLES)->filter(fn (int $threshold) => $threshold <= $xp)->keys()->last();
    }

    public static function findNextTitle(int $xp): ?string
    {
        return collect(self::TITLES)->filter(fn (int $threshold) => $threshold > $xp)->keys()->first();
    }

    public static function findGoalTitle(int $xp): ?string
    {
        return $xp < self::TITLES[self::ESCAPE_TITLE] ? self::ESCAPE_TITLE : static::findNextTitle($xp);
    }

    public static function countRemainingCheckIns(int $xp): ?int
    {
        $goalTitle = static::findGoalTitle($xp);

        return $goalTitle === null ? null : (int) ceil((self::TITLES[$goalTitle] - $xp) / self::CHECK_IN_XP);
    }

    public static function countEarnedTitles(int $xp): int
    {
        return collect(self::TITLES)->filter(fn (int $threshold) => $threshold <= $xp)->count();
    }

    public static function findBonusWeeks(Collection $xpHistories): ?int
    {
        $bonusReasons = array_flip(self::STREAK_BONUS_REASONS);
        $bonus = $xpHistories->first(fn (XpHistory $xpHistory) => isset($bonusReasons[$xpHistory->reason]));

        return $bonus === null ? null : $bonusReasons[$bonus->reason];
    }

    public function isThisWeekAchieved(): bool
    {
        return $this->thisWeekAttendanceCount >= self::WEEKLY_GOAL_DAYS;
    }

    public function getNextBonus(): array
    {
        $progressWeeks = $this->isThisWeekAchieved() && $this->streakWeeks === self::STREAK_CYCLE_WEEKS ? 0 : $this->streakWeeks;

        return [
            'weeks' => collect(self::STREAK_BONUS_XP)->keys()->first(fn (int $weeks) => $weeks > $progressWeeks),
            'progress_weeks' => $progressWeeks,
        ];
    }

    public function hasEarned(string $title): bool
    {
        return $this->xp >= self::getThreshold($title);
    }

    public function getTitle(): ?string
    {
        return static::findTitle($this->xp);
    }

    public function getNextTitle(): ?string
    {
        return static::findNextTitle($this->xp);
    }

    public function getNewTitle(): ?string
    {
        if ($this->todayXp === null) {
            return null;
        }

        $title = $this->getTitle();

        return $title !== static::findTitle($this->xp - $this->todayXp) ? $title : null;
    }

    public function getRepresentativeTitle(?string $chosenTitle): ?string
    {
        if ($chosenTitle !== null && array_key_exists($chosenTitle, self::TITLES) && $this->hasEarned($chosenTitle)) {
            return $chosenTitle;
        }

        return $this->hasEarned(self::DEFAULT_REPRESENTATIVE_TITLE) ? self::DEFAULT_REPRESENTATIVE_TITLE : null;
    }

    public static function countEarnedUsers(string $title): int
    {
        return User::query()->where('xp', '>=', self::getThreshold($title))->count();
    }
}
