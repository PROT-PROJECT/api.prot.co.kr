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
            'released_on' => $this->released_at === null ? null : substr((string) $this->released_at, 0, 10),
            'returned_days' => $this->returned_days,
            'cancellations' => $this->cancellations ?? [],
            'created_at' => (string) $this->created_at,
        ];
    }
}
