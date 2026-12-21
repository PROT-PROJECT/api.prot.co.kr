<?php

namespace Database\Factories;

use App\Models\Center;
use App\Models\MembershipProduct;

class MembershipProductFactory extends BaseFactory
{
    protected $model = MembershipProduct::class;

    public function definition(): array
    {
        $months = $this->faker->randomElement([1, 3, 6, 12]);

        return [
            'center_id' => Center::factory(),
            'name' => "정기 {$months}개월",
            'months' => $months,
            'price' => $months * 80000,
            'is_visible' => 1,
        ];
    }

    public function hidden(): static
    {
        return $this->state(['is_visible' => 0]);
    }
}
