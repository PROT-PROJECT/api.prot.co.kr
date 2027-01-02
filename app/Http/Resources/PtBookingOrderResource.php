<?php

namespace App\Http\Resources;

use App\Models\PtBookingOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// 결제 주문. 회원앱이 토스페이먼츠 결제창에 넘길 주문번호, 주문명, 금액과 결제창을 띄울 센터의 클라이언트 키다 (사용자 지시 11-30, 사용자 결정 12-11)
/** @mixin PtBookingOrder */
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
