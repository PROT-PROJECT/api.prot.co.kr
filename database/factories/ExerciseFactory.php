<?php

namespace Database\Factories;

use App\Enums\BodyPart;
use App\Models\Exercise;

class ExerciseFactory extends BaseFactory
{
    protected $model = Exercise::class;

    public function definition(): array
    {
        [$name, $equipment, $part] = $this->faker->randomElement([
            ['바벨 백 스쿼트', '스쿼트 랙 1·2', BodyPart::LOWER],
            ['레그 프레스 45°', '레그프레스 머신', BodyPart::LOWER],
            ['벤치프레스', '벤치프레스 1·2', BodyPart::CHEST],
            ['랫풀다운', '랫풀다운 머신', BodyPart::BACK],
            ['숄더 프레스', '덤벨 5~30kg', BodyPart::SHOULDER],
            ['플랭크', null, BodyPart::CORE],
            ['러닝머신', '트레드밀', BodyPart::CARDIO],
        ]);

        return [
            'name' => $name,
            'equipment' => $equipment,
            'part' => $part,
        ];
    }
}
