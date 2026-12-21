<?php

namespace App\Http\Resources;

use App\Models\WorkoutSet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkoutSetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'workout_id' => $this->workout_id,
            'routine_set_id' => $this->routine_set_id,
            'exercise_id' => $this->exercise_id,
            'weight' => (float) $this->weight,
            'reps' => $this->reps,
            'created_at' => $this->created_at,
        ];
    }
}
