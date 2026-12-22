<?php

namespace Database\Factories;

use App\Models\Center;
use App\Models\CenterFacility;

class CenterFacilityFactory extends BaseFactory
{
    protected $model = CenterFacility::class;

    const NAMES = ['PT룸', '샤워실', '사우나', '주차', '락커', 'GX', '수건 제공', '운동복 대여'];

    // 이름 뒤에 붙이는 번호. 후보에서 faker unique 로 고르면 후보 수를 넘겨 만들 때 OverflowException 이 나서 번호로 겹치지 않게 한다
    private static int $sequence = 0;

    public function definition(): array
    {
        return [
            'center_id' => Center::factory(),
            'name' => $this->faker->randomElement(self::NAMES) . ' ' . ++self::$sequence,
        ];
    }
}
