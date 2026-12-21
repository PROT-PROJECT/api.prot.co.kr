<?php

namespace Database\Factories;

use App\Models\Holiday;

class HolidayFactory extends BaseFactory
{
    protected $model = Holiday::class;

    public function definition(): array
    {
        return [
            'date' => $this->faker->unique()->dateTimeBetween('-1 year', '+1 year')->format('Y-m-d'),
            'name' => $this->faker->randomElement(['신정', '설날', '삼일절', '어린이날', '현충일', '광복절', '추석', '개천절', '한글날', '성탄절']),
        ];
    }
}
