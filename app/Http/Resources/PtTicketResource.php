<?php

namespace App\Http\Resources;

use App\Models\PtTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PtTicketResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $usedCount = $this->getUsedCount();

        return [
            'id' => $this->id,
            'center_user_id' => $this->center_user_id,
            'trainer_id' => $this->trainer_id,
            'name' => $this->name,
            'type' => $this->type,
            'lesson_count' => $this->lesson_count,
            'lesson_minutes' => $this->lesson_minutes,
            'price' => $this->price,
            'started_on' => $this->started_on,
            'expired_on' => $this->expired_on,
            'refunded_at' => $this->refunded_at,
            'used_count' => $usedCount,
            'remaining_count' => $this->getRemainingCount($usedCount),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
            'center' => CenterResource::make($this->whenLoaded('center')),
            'payment' => PaymentResource::make($this->whenLoaded('payment')),
        ];
    }
}
