<?php

namespace App\Http\Resources;

use App\Models\RoutineSet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RoutineSet */
class RoutineSetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'routine_exercise_id' => $this->routine_exercise_id,
            'order' => $this->order,
            'type' => $this->type,
            // decimal 이 글자("82.5")로 나오지 않게 숫자로 내려준다
            'weight' => (float) $this->weight,
            'reps' => $this->reps,
        ];
    }
}
