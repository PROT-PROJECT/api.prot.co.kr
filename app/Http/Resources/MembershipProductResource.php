<?php

namespace App\Http\Resources;

use App\Models\MembershipProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin MembershipProduct */
class MembershipProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'months' => $this->months,
            'price' => $this->price,
            'is_visible' => $this->is_visible,
            'pause_rule' => $this->pause_rule,
            'order' => $this->order,
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
