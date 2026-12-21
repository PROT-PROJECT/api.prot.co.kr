<?php

namespace App\Http\Resources;

use App\Models\Exercise;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExerciseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'equipment' => $this->equipment,
            'part' => $this->part,
            'order' => $this->order,
            'is_owned' => $this->whenHas('is_owned', fn () => $this->is_owned ? 1 : 0),
        ];
    }
}
