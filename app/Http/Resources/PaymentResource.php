<?php

namespace App\Http\Resources;

use App\Models\Payment;
use App\Utils\MathUtils;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'amount' => $this->amount,
            'discount_amount' => (int) $this->discount_amount,
            'method' => $this->method,
            'installment_months' => $this->installment_months,
            'status' => $this->status,
            'paid_at' => $this->paid_at,
            'refunded_at' => $this->refunded_at,
            'refund_amount' => $this->refund_amount,
            'supply_amount' => MathUtils::getSupplyAmount($this->amount),
            'tax_amount' => MathUtils::getTaxAmount($this->amount),
            'refund_supply_amount' => $refundTaxAmount === null ? null : $this->refund_amount - $refundTaxAmount,
            'refund_tax_amount' => $refundTaxAmount,
            'is_toss_payment' => $this->isTossPayment() ? 1 : 0,
            'is_refundable' => $this->getRefundRejectedMessage() === null ? 1 : 0,
            'toss_order_id' => $this->when($request->is('api/admin/*'), $this->toss_order_id),
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
