<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\MemberGrowth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/*
 * 회원 성장 (홈 출석과 칭호 요약 1030:3715, 체크인 나의 성장 바로가기 1030:3694, 나의 성장 1030:3214, 칭호 보관함 1030:3289, 마이 1005:7382)
 * resource 는 ['user' => User, 'growth' => MemberGrowth] 다
 */
class MemberGrowthResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource['user'];
        /** @var MemberGrowth $growth */
        $growth = $this->resource['growth'];

        $title = $growth->getTitle();
        $nextTitle = $growth->getNextTitle();
        $goalTitle = MemberGrowth::findGoalTitle($growth->xp);
        $representativeTitle = $growth->getRepresentativeTitle($user->representative_title);

        return [
            'xp' => $growth->xp,
            'attendance_count' => $growth->attendanceCount,
            'this_week_attendance_count' => $growth->thisWeekAttendanceCount,
            // 이번 회차에서 이어서 달성한 주 수 ('주 3일씩 2주 연속', 마이 '2주 연속')
            'streak_weeks' => $growth->streakWeeks,
            // 오늘 출석으로 얻은 XP ('오늘 체크인 +10 XP'). 오늘 출석하지 않았으면 null
            'today_xp' => $growth->todayXp,
            'xp_title' => $title,
            'xp_title_xp' => $title === null ? null : MemberGrowth::getThreshold($title),
            'next_xp_title' => $nextTitle,
            'next_xp_title_xp' => $nextTitle === null ? null : MemberGrowth::getThreshold($nextTitle),
            'new_xp_title' => $growth->getNewTitle(),
            'goal_title' => $goalTitle,
            'remaining_check_ins' => MemberGrowth::countRemainingCheckIns($growth->xp),
            'earned_title_count' => MemberGrowth::countEarnedTitles($growth->xp),
            'title_count' => count(MemberGrowth::TITLES),
            'representative_title' => $representativeTitle,
            'representative_title_user_count' => $representativeTitle === null ? null : MemberGrowth::countEarnedUsers($representativeTitle),
            'xp_titles' => collect(MemberGrowth::TITLES)
                ->map(fn (int $threshold, string $title) => ['title' => $title, 'threshold' => $threshold, 'is_earned' => $growth->hasEarned($title) ? 1 : 0])
                ->values(),
        ];
    }
}
