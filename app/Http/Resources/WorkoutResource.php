<?php

namespace App\Http\Resources;

use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkoutResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'routine_id' => $this->routine_id,
            'started_at' => $this->started_at,
            'ended_at' => $this->ended_at,
            'paused_at' => $this->paused_at,
            'elapsed_seconds' => $this->getElapsedSeconds(),
            'types' => $this->types,
            'routine' => RoutineResource::make($this->whenLoaded('routine')),
            'workout_sets' => WorkoutSetResource::collection($this->whenLoaded('workoutSets')),
            'current_routine_set_id' => $this->getCurrentRoutineSetId(),
        ];
    }
}
