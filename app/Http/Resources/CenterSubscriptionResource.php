<?php

namespace App\Http\Resources;

use App\Enums\SubscriptionPaymentStatus;
use App\Models\CenterSubscription;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionBilling;
use App\Services\TossBilling;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CenterSubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $amounts = $this->monthly_price === null ? null : SubscriptionPayment::getAmountsOf($this->monthly_price);
        $scheduledAmounts = $this->scheduled_monthly_price === null ? null : SubscriptionPayment::getAmountsOf($this->scheduled_monthly_price);

        return [
            'status' => $this->status,
            'is_usable' => $this->isUsable() ? 1 : 0,
            'is_exempt' => $this->is_exempt,
            'is_billing_enabled' => TossBilling::isEnabled() ? 1 : 0,
            'monthly_price' => $this->monthly_price,
            'tax_amount' => $amounts['tax_amount'] ?? null,
            'charge_amount' => $amounts['amount'] ?? null,
            'scheduled_monthly_price' => $this->scheduled_monthly_price,
            'scheduled_charge_amount' => $scheduledAmounts['amount'] ?? null,
            'scheduled_price_on' => $this->scheduled_price_on,
            'billing_day' => $this->billing_day,
            'new_billing_day' => $this->getNewBillingDay(),
            'period_started_on' => $this->period_started_on,
            'period_ended_on' => $this->period_ended_on,
            'is_period_ended' => $this->period_ended_on !== null && $this->isPeriodEnded() ? 1 : 0,
            'next_charge_on' => $this->next_charge_on,
            'remaining_retry_count' => SubscriptionBilling::RETRY_MAX_COUNT - $this->retry_count,
            'card_company' => $this->card_company,
            'card_number' => $this->card_number,
            'cancel_requested_at' => $this->cancel_requested_at,
            'ended_at' => $this->ended_at,
            'end_reason' => $this->end_reason,
            'has_confirming_payment' => $this->latestPayment?->status === SubscriptionPaymentStatus::CONFIRMING ? 1 : 0,
            'failure_message' => $this->latestPayment?->failure_message,
            'customer_key' => $this->when($request->is('api/owner/*'), $this->customer_key),
        ];
    }
}
