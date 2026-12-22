<?php

namespace App\Http\Resources;

use App\Models\CheckIn;
use App\Services\MemberGrowth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CheckIn */
class CheckInResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_user_id' => $this->center_user_id,
            'method' => $this->method,
            'checked_in_on' => $this->checked_in_on,
            'checked_in_at' => $this->checked_in_at,
            'checked_out_at' => $this->checked_out_at,
            // 입장 6시간 뒤 명령이 채운 퇴장이면 1. 실제로 나간 시각이 아니라서 화면이 퇴장 시각을 보여주지 않고 머문 시간은 null 이다. 운동을 끝내 남은 퇴장은 0 이다
            'is_auto_checked_out' => $this->is_auto_checked_out,
            'duration_minutes' => $this->getDurationMinutes(),
            // 그날 끝낸 운동의 운동 부위, 유형과 운동 시간(초). 체크인 목록(CheckIn::loadDayWorkouts)만 싣는다
            'workout_types' => $this->when($this->relationLoaded('dayWorkouts'), fn () => $this->getWorkoutTypes()),
            'workout_seconds' => $this->when($this->relationLoaded('dayWorkouts'), fn () => $this->getWorkoutSeconds()),
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
            'reward_xp' => $this->when($this->relationLoaded('xpHistories'), fn () => (int) $this->xpHistories->sum('xp')),
            'reward_point' => $this->when($this->relationLoaded('pointHistories'), fn () => (int) $this->pointHistories->sum('point')),
            'bonus_weeks' => $this->when($this->relationLoaded('xpHistories'), fn () => MemberGrowth::findBonusWeeks($this->xpHistories)),
            'reward' => $this->when($this->reward !== null, fn () => AttendanceRewardResource::make($this->reward)),
        ];
    }
}
