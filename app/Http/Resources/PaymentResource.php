<?php

namespace App\Http\Resources;

use App\Models\Payment;
use App\Utils\MathUtils;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Payment */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $refundTaxAmount = $this->getRefundTaxAmount();

        return [
            'id' => $this->id,
            'center_user_id' => $this->when(!$request->is('api/admin/*'), $this->center_user_id),
            'trainer_id' => $this->when(!$request->is('api/admin/*'), $this->trainer_id),
            'membership_id' => $this->membership_id,
            'pt_ticket_id' => $this->pt_ticket_id,
            'product_name' => $this->product_name,
            'lesson_minutes' => $this->whenLoaded('ptTicket', fn () => $this->ptTicket->lesson_minutes),
            'amount' => $this->amount,
            'discount_amount' => (int) $this->discount_amount,
            'method' => $this->method,
            'installment_months' => $this->installment_months,
            'status' => $this->status,
            'paid_at' => $this->paid_at,
            'refunded_at' => $this->refunded_at,
            'refund_amount' => $this->refund_amount,
            // 거래명세서의 공급가액과 세액. 센터의 과세 유형을 받지 않아 일반과세자 기준(부가세 10%)이다. 환불 값은 환불한 결제에만 있다 (정해야할것 10-B6)
            'supply_amount' => MathUtils::getSupplyAmount($this->amount),
            'tax_amount' => MathUtils::getTaxAmount($this->amount),
            'refund_supply_amount' => $refundTaxAmount === null ? null : $this->refund_amount - $refundTaxAmount,
            'refund_tax_amount' => $refundTaxAmount,
            // 회원앱에서 토스페이먼츠로 받은 결제인지 (1, 0). 대표 결제 내역은 이 결제에만 영수증 출력을 보여준다
            'is_toss_payment' => $this->isTossPayment() ? 1 : 0,
            // 대표가 지금 환불할 수 있는지 (1, 0). 환불한 결제와 아직 수락하지 않은 예약 신청의 결제는 0 이다 (Payment::getRefundRejectedMessage, 대표 결제 내역 [환불하기])
            'is_refundable' => $this->getRefundRejectedMessage() === null ? 1 : 0,
            'toss_order_id' => $this->when($request->is('api/admin/*'), $this->toss_order_id),
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
