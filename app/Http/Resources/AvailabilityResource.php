<?php

namespace App\Http\Resources;

use App\Models\Availability;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AvailabilityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'center_id' => $this->center_id,
            'day' => $this->day,
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'repeat_type' => $this->repeat_type,
            'slot_minutes' => $this->slot_minutes,
            'started_on' => $this->started_on,
            'ended_on' => $this->ended_on,
            'created_at' => $this->created_at,
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
