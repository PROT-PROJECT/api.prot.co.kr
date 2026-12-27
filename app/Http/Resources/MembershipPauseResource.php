<?php

namespace App\Http\Resources;

use App\Models\MembershipPause;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MembershipPauseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_user_id' => $this->center_user_id,
            'member_name' => $this->whenLoaded('centerUser', fn () => $this->centerUser->name),
            'status' => $this->status,
            'started_on' => $this->started_on,
            'ended_on' => $this->ended_on,
            'days' => MembershipPause::getDays($this->started_on, $this->ended_on),
            'tickets' => $this->items ?? [],
            'reject_reason' => $this->reject_reason,
            'retro_reason' => $this->retro_reason,
            'is_released' => (int) ($this->released_at !== null),
        ];
    }
}
