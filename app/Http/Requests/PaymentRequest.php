<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Requests\Owner\PaymentRequest as OwnerPaymentRequest;

class PaymentRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'status' => ['nullable', PaymentStatus::ruleIn()],
                'method' => ['nullable', PaymentMethod::ruleIn()],
                ...OwnerPaymentRequest::periodRules(),
                'order_by' => ['nullable', 'in:id,amount,paid_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
