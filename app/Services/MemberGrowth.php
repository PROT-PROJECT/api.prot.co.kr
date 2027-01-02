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

/*
 * 회원 성장: 출석으로 쌓는 경험치(XP)와 칭호 (Figma 수정본 경험치와 칭호 안내 1030:3255, 신규 페이지 출석, 포인트, 칭호 운영안 477:2582)
 * - 한국 시간 하루 첫 센터 출석(인증 출석)에 10 XP. 같은 날 다시 출석해도(다른 센터 포함) 하루로 센다
 * - 월~일 중 서로 다른 3일에 출석하면 한 주 달성이다. 이어서 달성한 주가 2주가 되면 +20 XP, 4주가 되면 +50 XP 이고 그 주 세 번째 출석에 준다
 *   4주차에는 4주 보너스만 주고 다음 주부터 새 회차를 센다. 달성하지 못하고 지난 주가 있으면 이어진 주 수만 처음부터 다시 센다
 * - XP 는 쓰지 않고 줄지 않는다. 계정 단위로 쌓아서 헬스장을 바꿔도 이어진다 (정해야할것 회원-19)
 * 값은 회원의 출석 기록(모든 센터 명부 행, 지운 명부 행 포함)에서 그때 센다. 칭호를 얻은 회원 수를 세려고 누적 XP 와 출석일은 users 에도 남긴다 (User::refreshGrowth)
 */
class MemberGrowth
{
    const CHECK_IN_XP = 10;

    // 한 주 달성에 필요한 서로 다른 출석일
    const WEEKLY_GOAL_DAYS = 3;

    // 이어서 달성한 주 수 => 그 주에 주는 보너스 XP. 마지막 주(4주)를 채우면 다음 주부터 새 회차다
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

        // 주(월요일 날짜) => 그 주에 출석한 날 (날짜 순)
        $datesByWeek = $attendanceDates->groupBy(fn (string $date) => Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString());

        $streakWeeks = 0;
        $todayBonusWeeks = null;
        $isCycleCompletedThisWeek = false;

        for ($week = Carbon::parse($attendanceDates->first())->startOfWeek(Carbon::MONDAY); $week->lte($currentWeek); $week->addWeek()) {
            $weekDates = $datesByWeek->get($week->toDateString(), collect())->values();
            $isCurrentWeek = $week->equalTo($currentWeek);

            if ($weekDates->count() < self::WEEKLY_GOAL_DAYS) {
                // 지난 주를 달성하지 못했으면 이어진 주 수를 처음부터 센다. 이번 주는 아직 끝나지 않아 끊지 않는다
                if (!$isCurrentWeek) {
                    $streakWeeks = 0;
                }

                continue;
            }

            $streakWeeks++;

            if (isset(self::STREAK_BONUS_XP[$streakWeeks]) && $weekDates->get(self::WEEKLY_GOAL_DAYS - 1) === $todayDate) {
                $todayBonusWeeks = $streakWeeks;
            }

            // 4주를 채우면 다음 주부터 새 회차다. 채운 주가 이번 주면 이번 주 동안은 4주 연속으로 보인다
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
