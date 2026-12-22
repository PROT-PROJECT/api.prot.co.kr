<?php

namespace App\Http\Resources;

use App\Enums\SubscriptionPaymentStatus;
use App\Models\CenterSubscription;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionBilling;
use App\Services\TossBilling;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/*
 * 센터 이용요금 구독 (대표 웹 요금 결제 화면과 안내 배너, 관리자 센터 관리). 회원, 트레이너 응답에는 넣지 않는다 (CenterResource).
 * 빌링키는 어느 응답에도 넣지 않는다. 카드는 카드사 이름과 토스페이먼츠가 일부를 가려서 준 번호만 준다
 */
/** @mixin CenterSubscription */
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
            // 이 서버가 이용요금을 결제할 수 있는지 (자동결제 키). 0 이면 카드 등록과 금액 입력을 막는다
            'is_billing_enabled' => TossBilling::isEnabled() ? 1 : 0,
            // 월 이용요금은 부가세 별도 금액이고, 매달 charge_amount(부가세 포함)를 결제한다. 프로티가 금액을 등록하지 않았으면 null 이다
            'monthly_price' => $this->monthly_price,
            'tax_amount' => $amounts['tax_amount'] ?? null,
            'charge_amount' => $amounts['amount'] ?? null,
            // 이용 중에 바꾼 금액과 그 금액을 처음 결제하는 날
            'scheduled_monthly_price' => $this->scheduled_monthly_price,
            'scheduled_charge_amount' => $scheduledAmounts['amount'] ?? null,
            'scheduled_price_on' => $this->scheduled_price_on,
            'billing_day' => $this->billing_day,
            // 지금 첫 결제나 다시 하는 결제를 하면 정해지는 매월 결제일 (오늘 날짜). 값이 있으면 결제하거나 카드를 등록할 때 charge_amount 와 이 결제일에 동의를 받는다. 매달 결제하고 있으면 null 이다
            'new_billing_day' => $this->getNewBillingDay(),
            'period_started_on' => $this->period_started_on,
            'period_ended_on' => $this->period_ended_on,
            // 결제한 이용 기간이 지났는지. 지났으면 해지를 신청하는 즉시 이용이 끝난다 (결제일 아침, 다시 결제하는 중)
            'is_period_ended' => $this->period_ended_on !== null && $this->isPeriodEnded() ? 1 : 0,
            // 다음 결제일. 결제 실패 상태면 다음에 다시 결제하는 날이고, 그날을 넣어 remaining_retry_count 번 다시 결제한다
            'next_charge_on' => $this->next_charge_on,
            'remaining_retry_count' => SubscriptionBilling::RETRY_MAX_COUNT - $this->retry_count,
            'card_company' => $this->card_company,
            'card_number' => $this->card_number,
            'cancel_requested_at' => $this->cancel_requested_at,
            'ended_at' => $this->ended_at,
            'end_reason' => $this->end_reason,
            // 토스페이먼츠의 답을 받지 못해 결제됐는지 확인하고 있는지. 끝날 때까지 결제, 카드 변경, 해지를 받지 않는다
            'has_confirming_payment' => $this->latestPayment?->status === SubscriptionPaymentStatus::CONFIRMING ? 1 : 0,
            // 가장 최근 결제가 실패한 이유. 그 뒤에 결제했으면 null 이다
            'failure_message' => $this->latestPayment?->failure_message,
            // 카드 등록창에 넘기는 구매자 값
            'customer_key' => $this->when($request->is('api/owner/*'), $this->customer_key),
        ];
    }
}
