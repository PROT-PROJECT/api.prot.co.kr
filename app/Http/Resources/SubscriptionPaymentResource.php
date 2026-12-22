<?php

namespace App\Http\Resources;

use App\Models\SubscriptionPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// 센터 이용요금 결제 (대표 웹 요금 결제 내역, 관리자 이용요금 결제)
/** @mixin SubscriptionPayment */
class SubscriptionPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isAdmin = $request->is('api/admin/*');

        return [
            'id' => $this->id,
            'status' => $this->status,
            'period_started_on' => $this->period_started_on,
            'period_ended_on' => $this->period_ended_on,
            'supply_amount' => $this->supply_amount,
            'tax_amount' => $this->tax_amount,
            'amount' => $this->amount,
            'card_company' => $this->card_company,
            'card_number' => $this->card_number,
            // 토스페이먼츠 영수증 주소. 열면 거래 당사자인지 먼저 확인해서 승인번호, 결제 금액, 결제일을 같이 보여준다. 결제하지 못한 결제는 null 이다
            'receipt_url' => $this->receipt_url,
            'card_approval_number' => $this->card_approval_number,
            'failure_message' => $this->failure_message,
            'paid_at' => $this->paid_at,
            'refund_amount' => $this->refund_amount,
            'refunded_at' => $this->refunded_at,
            'created_at' => $this->created_at,
            // 관리자만 보는 값. 토스페이먼츠 상점관리자에서 결제를 찾는 주문번호, 거절 코드, 예약 명령이 결제했는지, 환불 사유
            'order_id' => $this->when($isAdmin, $this->order_id),
            'failure_code' => $this->when($isAdmin, $this->failure_code),
            'is_scheduled' => $this->when($isAdmin, $this->is_scheduled),
            'refund_reason' => $this->when($isAdmin, $this->refund_reason),
            'is_refundable' => $this->when($isAdmin, fn () => $this->getRefundRejectedMessage() === null ? 1 : 0),
            'center' => $this->when($isAdmin && $this->relationLoaded('subscription'), fn () => CenterResource::make($this->subscription->center)),
        ];
    }
}
