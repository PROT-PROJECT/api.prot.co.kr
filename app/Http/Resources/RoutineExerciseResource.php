<?php

namespace App\Http\Resources;

use App\Models\RoutineExercise;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RoutineExercise */
class RoutineExerciseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'routine_id' => $this->routine_id,
            'exercise_id' => $this->exercise_id,
            'order' => $this->order,
            'rest_seconds' => $this->rest_seconds,
            'tempo' => $this->tempo,
            'target_rpe' => $this->target_rpe,
            'comment' => $this->comment,
            'exercise' => ExerciseResource::make($this->whenLoaded('exercise')),
            'routine_sets' => RoutineSetResource::collection($this->whenLoaded('routineSets')),
        ];
    }
}
