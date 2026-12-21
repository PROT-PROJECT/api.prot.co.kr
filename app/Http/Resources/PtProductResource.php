<?php

namespace App\Http\Resources;

use App\Models\PtProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PtProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'type' => $this->type,
            'name' => $this->name,
            'subtitle' => $this->subtitle,
            'lesson_count' => $this->lesson_count,
            'lesson_minutes' => $this->lesson_minutes,
            'price' => $this->price,
            'valid_months' => $this->valid_months,
            'is_visible' => $this->is_visible,
            'order' => $this->order,
            'price_per_lesson' => $this->getPricePerLesson(),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
