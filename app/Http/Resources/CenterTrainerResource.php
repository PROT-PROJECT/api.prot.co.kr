<?php

namespace App\Http\Resources;

use App\Models\CenterTrainer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CenterTrainerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'trainer_id' => $this->trainer_id,
            'status' => $this->status,
            'joined_on' => $this->joined_on,
            'is_current' => $this->whenHas('is_current'),
            'tenure_years' => $this->whenHas('user_count', fn () => $this->getTenureYears()),
            'user_count' => $this->whenHas('user_count'),
            'user_change_count' => $this->whenHas('user_count', fn () => $this->getUserChangeCount()),
            'single_pt_amount' => $this->whenHas('user_count', fn () => (int) $this->single_pt_amount),
            'single_pt_count' => $this->whenHas('single_pt_count'),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
