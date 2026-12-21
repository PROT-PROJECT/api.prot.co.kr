<?php

namespace App\Http\Resources;

use App\Models\PtBookingOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PtBookingOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'order_id' => $this->order_id,
            'order_name' => $this->order_name,
            'amount' => (int) $this->amount,
            'user_coupon_id' => $this->user_coupon_id,
            'discount_amount' => (int) $this->discount_amount,
            'client_key' => $this->centerTossKey?->client_key,
        ];
    }
}
