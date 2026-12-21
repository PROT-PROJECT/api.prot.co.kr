<?php

namespace App\Http\Resources;

use App\Models\RoutineSet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RoutineSetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'routine_exercise_id' => $this->routine_exercise_id,
            'order' => $this->order,
            'type' => $this->type,
            'weight' => (float) $this->weight,
            'reps' => $this->reps,
        ];
    }
}
