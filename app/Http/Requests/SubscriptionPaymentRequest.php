<?php

namespace App\Http\Requests;

use App\Enums\SubscriptionPaymentStatus;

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
