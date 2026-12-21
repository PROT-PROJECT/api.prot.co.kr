<?php

namespace Database\Factories;

use App\Enums\CouponTarget;
use App\Models\Center;
use App\Models\Coupon;

class CouponFactory extends BaseFactory
{
    protected $model = Coupon::class;

    public function definition(): array
    {
        return [
            'center_id' => Center::factory(),
            'name' => 'PT 3,000원 할인권',
            'required_point' => 1000,
            'discount_amount' => 3000,
            'target' => CouponTarget::ALL,
            'min_payment_amount' => 0,
            'valid_days' => 30,
            'monthly_limit' => null,
            'is_visible' => 1,
        ];
    }
}
