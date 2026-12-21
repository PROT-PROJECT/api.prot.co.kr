<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\MemberGrowth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MemberGrowthResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->resource['user'];
        $growth = $this->resource['growth'];

        $title = $growth->getTitle();
        $nextTitle = $growth->getNextTitle();
        $goalTitle = MemberGrowth::findGoalTitle($growth->xp);
        $representativeTitle = $growth->getRepresentativeTitle($user->representative_title);

        return [
            'xp' => $growth->xp,
            'attendance_count' => $growth->attendanceCount,
            'this_week_attendance_count' => $growth->thisWeekAttendanceCount,
            'streak_weeks' => $growth->streakWeeks,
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
