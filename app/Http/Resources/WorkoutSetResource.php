<?php

namespace App\Http\Resources;

use App\Models\WorkoutSet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WorkoutSet */
class WorkoutSetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'workout_id' => $this->workout_id,
            'routine_set_id' => $this->routine_set_id,
            'exercise_id' => $this->exercise_id,
            // decimal 이 글자로 나오지 않게 숫자로 내려준다
            'weight' => (float) $this->weight,
            'reps' => $this->reps,
            'created_at' => $this->created_at,
        ];
    }
}
