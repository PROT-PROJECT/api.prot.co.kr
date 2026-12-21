<?php

namespace App\Http\Requests;

use App\Models\UserCoupon;
use Illuminate\Validation\Rule;

class UserCouponRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'tab' => ['required', 'string', Rule::in(UserCoupon::TABS)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function forPayment()
    {
        return [
            'pt_product_id' => ['required', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
