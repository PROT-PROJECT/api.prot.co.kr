<?php

namespace App\Http\Requests\Owner;

use App\Enums\PaymentMethod;
use App\Enums\UserStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\Payment;
use Illuminate\Validation\Rule;

class CenterUserRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'status' => ['nullable', Rule::in(UserStatus::getOwnerValues())],
            'word' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [...self::userRules(), ...self::registrationRules()];
    }

    public function update()
    {
        return [...self::userRules(), ...self::registrationRules()];
    }

    public function requestLink()
    {
        return [
            'ids' => ['required', 'array'],
            'ids.*' => ['required', 'integer'],
        ];
    }

    public static function userRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'contact' => ['required', 'string', 'regex:/^\d{10,11}$/'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'joined_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public static function registrationRules(): array
    {
        return [
            'membership_product_id' => ['nullable', 'integer'],
            'pt_product_id' => ['nullable', 'integer'],
            'trainer_id' => ['nullable', 'integer'],
            'method' => ['nullable', PaymentMethod::ruleIn()],
            'installment_months' => ['nullable', 'integer', Rule::in(Payment::INSTALLMENT_MONTHS)],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
