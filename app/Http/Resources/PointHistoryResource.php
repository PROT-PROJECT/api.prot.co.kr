<?php

namespace App\Http\Resources;

use App\Models\PointHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PointHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reason' => $this->reason,
            'reason_label' => $this->getReasonLabel(),
            'point' => (int) $this->point,
            'remaining_point' => $this->point > 0 ? (int) $this->remaining_point : null,
            'expires_on' => $this->expires_on,
            'created_at' => $this->created_at,
            'owner_name' => $this->whenLoaded('owner', fn () => $this->owner?->name),
        ];
    }
}
