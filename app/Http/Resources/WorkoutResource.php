<?php

namespace App\Http\Resources;

use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Workout */
class WorkoutResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'routine_id' => $this->routine_id,
            'started_at' => $this->started_at,
            'ended_at' => $this->ended_at,
            // 멈춘 시각. 멈추지 않았으면 null
            'paused_at' => $this->paused_at,
            // 이 응답을 만든 때의 운동 시간(초). 멈춘 시간을 뺐다. 프론트는 받은 때부터 1초씩 더한다 (멈춘 동안은 그대로)
            'elapsed_seconds' => $this->getElapsedSeconds(),
            // 운동 기록에서 고른 운동 부위, 유형 (WorkoutType 목록). 남기기 전이면 null
            'types' => $this->types,
            // 루틴 없이 시작한 운동(홈 [운동 시작])은 null 이다
            'routine' => RoutineResource::make($this->whenLoaded('routine')),
            'workout_sets' => WorkoutSetResource::collection($this->whenLoaded('workoutSets')),
            // 루틴 진행의 진행 중 카드, "SET 3 입력", 운동 진행 막대는 이 값과 workout_sets 로 프론트가 그린다
            'current_routine_set_id' => $this->getCurrentRoutineSetId(),
        ];
    }
}
