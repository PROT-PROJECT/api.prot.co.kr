<?php

namespace App\Http\Requests;

use App\Enums\SubscriptionPaymentStatus;

// 관리자 이용요금 결제 목록과 환불. 대표의 결제 내역은 Owner\SubscriptionRequest 를 쓴다
class SubscriptionPaymentRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'center_id' => ['nullable', 'integer'],
            'status' => ['nullable', SubscriptionPaymentStatus::ruleIn()],
            'started_at' => ['nullable', 'date'],
            'ended_at' => ['nullable', 'date'],
            'order_by' => ['nullable', 'in:id,amount,paid_at,created_at'],
            'order_direction' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 결제 금액보다 큰지는 SubscriptionBilling::refund 가 잠근 결제 행으로 확인한다. 사유는 토스페이먼츠에도 남고 200자까지 받는다
    public function refund()
    {
        return [
            'refund_amount' => ['required', 'integer', 'min:1', 'max_digits:10'],
            'refund_reason' => ['required', 'string', 'max:200'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
