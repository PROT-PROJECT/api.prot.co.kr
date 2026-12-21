<?php

namespace App\Http\Resources;

use App\Models\CheckIn;
use App\Services\MemberGrowth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'is_auto_checked_out' => $this->is_auto_checked_out,
            'duration_minutes' => $this->getDurationMinutes(),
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
