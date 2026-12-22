<?php

namespace App\Http\Resources;

use App\Models\Membership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Membership */
class MembershipResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_user_id' => $this->center_user_id,
            'name' => $this->name,
            'months' => $this->months,
            'price' => $this->price,
            'started_on' => $this->started_on,
            'ended_on' => $this->ended_on,
            'refunded_at' => $this->refunded_at,
            'remaining_days' => $this->getRemainingDays(),
            'is_active' => $this->isActive(),
            'center' => CenterResource::make($this->whenLoaded('center')),
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
        ];
    }
}
