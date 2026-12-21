<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

class SubscriptionRequest extends BaseFormRequest
{
    public function registerCard()
    {
        return [
            'auth_key' => ['required', 'string', 'max:300'],
            'customer_key' => ['required', 'string', 'max:50'],
            ...$this->getAgreedTermsRules(),
        ];
    }

    public function pay()
    {
        return $this->getAgreedTermsRules();
    }

    public function payments()
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }

    private function getAgreedTermsRules(): array
    {
        return [
            'agreed_amount' => ['nullable', 'integer', 'required_with:agreed_billing_day'],
            'agreed_billing_day' => ['nullable', 'integer', 'required_with:agreed_amount'],
        ];
    }

    public function getAgreedTerms(): ?array
    {
        return $this->filled('agreed_amount')
            ? ['amount' => (int) $this->agreed_amount, 'billing_day' => (int) $this->agreed_billing_day]
            : null;
    }
}
