<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Requests\Owner\PaymentRequest as OwnerPaymentRequest;

// 관리자 결제 목록. 결제는 11 대표 회원 등록이 만들고 관리자는 보기만 한다. 대표는 Owner\PaymentRequest 를 쓴다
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
