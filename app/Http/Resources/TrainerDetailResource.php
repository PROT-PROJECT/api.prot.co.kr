<?php

namespace App\Http\Resources;

use App\Models\Trainer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TrainerDetailResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'can_message' => $this->whenHas('can_message'),
            'gender' => $this->gender,
            'img' => $this->img()->useMedia(),
            'trainer_profile' => TrainerProfileResource::make($this->trainerProfile),
            'satisfied_user_count' => (int) $this->satisfied_user_count,
            'top_keywords' => $this->when($this->topKeywords !== null, fn () => $this->topKeywords),
            'next_slots' => $this->when($this->nextSlots !== null, fn () => $this->nextSlots),
            'centers' => CenterTrainerResource::collection($this->whenLoaded('centerTrainers')),
        ];
    }
}
