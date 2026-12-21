<?php

namespace Database\Factories;

use App\Models\Center;
use App\Models\Owner;

class CenterFactory extends BaseFactory
{
    protected $model = Center::class;

    public function definition(): array
    {
        return [
            'owner_id' => Owner::factory(),
            'name' => $this->faker->randomElement(['스트롱핏', '바디핏', '코어짐', '짐무드']) . ' ' . $this->faker->randomElement(['강남점', '역삼점', '선릉점', '삼성점']),
            'code' => Center::generateCode(),
            'business_number' => $this->faker->numerify('##########'),
            'contact' => $this->fakeTelephoneNumber(),
            'address' => $this->faker->address(),
            'introduction' => $this->faker->sentence(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (Center $center) => $center->subscription()->update(['is_exempt' => 1, 'monthly_price' => null]));
    }
}
