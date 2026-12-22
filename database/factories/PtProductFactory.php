<?php

namespace Database\Factories;

use App\Enums\PtProductType;
use App\Models\Center;
use App\Models\PtProduct;
use App\Models\Trainer;

class PtProductFactory extends BaseFactory
{
    protected $model = PtProduct::class;

    public function definition(): array
    {
        $lessonCount = $this->faker->randomElement([10, 15, 20, 30]);

        return [
            'center_id' => Center::factory(),
            'trainer_id' => Trainer::factory(),
            'type' => PtProductType::NORMAL,
            'name' => "PT {$lessonCount}회",
            'subtitle' => null,
            'lesson_count' => $lessonCount,
            'lesson_minutes' => 60,
            'price' => $lessonCount * 60000,
            'valid_months' => 6,
            'is_visible' => 1,
        ];
    }

    // 무료 체험. 가격이 0원이면 TRIAL 이다 (10)
    public function trial(): static
    {
        return $this->state([
            'type' => PtProductType::TRIAL,
            'name' => 'PT 무료 체험',
            'lesson_count' => 1,
            'price' => 0,
            'valid_months' => 1,
        ]);
    }

    public function hidden(): static
    {
        return $this->state(['is_visible' => 0]);
    }
}
