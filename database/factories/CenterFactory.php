<?php

namespace Database\Factories;

use App\Models\Center;
use App\Models\Owner;

// 센터를 만들면 Center 의 created 이벤트가 운영 시간, 상담 시간 16줄과 이용요금 구독 행을 같이 만든다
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

    // 결제 없이 이용하고 이용요금도 등록되지 않은 센터로 만든다. 자동결제 키가 있는 서버에서 시더를 돌리거나 테스트가 키를 넣어도 센터가 막히지 않게 한다
    // 그 서버에 새 센터의 기본 월 이용요금(SUBSCRIPTION_DEFAULT_MONTHLY_PRICE)이 있어도 금액을 비워 대표 웹에 요금 결제 탭이 나오지 않게 한다 (ownerBilling.js 의 hasNoBilling)
    public function configure(): static
    {
        return $this->afterCreating(fn (Center $center) => $center->subscription()->update(['is_exempt' => 1, 'monthly_price' => null]));
    }
}
