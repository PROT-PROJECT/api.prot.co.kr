<?php

namespace App\Http\Requests\Owner;

use App\Enums\PaymentMethod;
use App\Http\Requests\BaseFormRequest;
use App\Models\Payment;
use Illuminate\Validation\Rule;

class PaymentRequest extends BaseFormRequest
{
    public function summary()
    {
        return self::periodRules();
    }

    public function index()
    {
        return [
            ...self::periodRules(),
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [
            'pt_ticket_id' => ['required', 'integer'],
            'method' => ['required', PaymentMethod::ruleIn()],
            'installment_months' => ['nullable', 'integer', Rule::in(Payment::INSTALLMENT_MONTHS)],
        ];
    }

    public function refund()
    {
        return [
            'refund_amount' => ['required', 'integer', 'min:1', 'max_digits:10'],
        ];
    }

    public static function periodRules(): array
    {
        return [
            'started_at' => ['nullable', 'date'],
            'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
