<?php

namespace App\Http\Resources;

use App\Models\Consultation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConsultationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'center_user_id' => $this->center_user_id,
            'purpose' => $this->purpose,
            'visited_at' => $this->visited_at,
            'description' => $this->description,
            'status' => $this->status,
            'reject_reason' => $this->reject_reason,
            'answered_at' => $this->answered_at,
            'created_at' => $this->created_at,
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
        ];
    }
}
