<?php

namespace App\Http\Resources;

use App\Models\SubscriptionPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'receipt_url' => $this->receipt_url,
            'card_approval_number' => $this->card_approval_number,
            'failure_message' => $this->failure_message,
            'paid_at' => $this->paid_at,
            'refund_amount' => $this->refund_amount,
            'refunded_at' => $this->refunded_at,
            'created_at' => $this->created_at,
            'order_id' => $this->when($isAdmin, $this->order_id),
            'failure_code' => $this->when($isAdmin, $this->failure_code),
            'is_scheduled' => $this->when($isAdmin, $this->is_scheduled),
            'refund_reason' => $this->when($isAdmin, $this->refund_reason),
            'is_refundable' => $this->when($isAdmin, fn () => $this->getRefundRejectedMessage() === null ? 1 : 0),
            'center' => $this->when($isAdmin && $this->relationLoaded('subscription'), fn () => CenterResource::make($this->subscription->center)),
        ];
    }
}
