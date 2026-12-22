<?php

namespace App\Http\Resources;

use App\Models\Routine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Routine */
class RoutineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_user_id' => $this->center_user_id,
            'trainer_id' => $this->trainer_id,
            'title' => $this->title,
            'body_part' => $this->body_part,
            'difficulty' => $this->difficulty,
            'target_minutes' => $this->target_minutes,
            'memo' => $this->memo,
            // 반복 요일 (Weekday MON ~ SUN). 고르지 않았으면 빈 목록
            'repeat_weekdays' => $this->repeat_weekdays ?? [],
            'is_start_alarm_on' => $this->is_start_alarm_on,
            'start_alarm_time' => $this->start_alarm_time,
            'is_draft' => $this->is_draft,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // 루틴 카드 운동 수 "6개"
            'routine_exercises_count' => $this->whenCounted('routineExercises'),
            'routine_exercises' => RoutineExerciseResource::collection($this->whenLoaded('routineExercises')),
        ];
    }
}
