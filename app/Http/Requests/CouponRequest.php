<?php

namespace App\Http\Requests;

use App\Models\UserCoupon;

class CouponRequest extends BaseFormRequest
{
    public function exchange()
    {
        return [
            'exchange_key' => ['required', 'string', 'max:' . UserCoupon::EXCHANGE_KEY_MAX_LENGTH],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
