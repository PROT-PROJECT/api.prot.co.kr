<?php

namespace Database\Factories;

use App\Models\Owner;

// 센터 대표 계정. 헬스장 코드와 비밀번호(1234)로 로그인한다. 센터는 CenterFactory 가 owner_id 로 이어 만든다
class OwnerFactory extends BaseFactory
{
    protected $model = Owner::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
            'contact' => $this->fakePhoneNumber(),
            'email' => $this->faker->unique()->safeEmail(),
            'password' => '1234',
            'terms_agreed_at' => now(),
        ];
    }

    // 며칠 전에 탈퇴한 계정 (7일 재가입 막기 확인)
    public function withdrawn(int $daysAgo = 1): static
    {
        return $this->state(fn () => [
            'deleted_at' => now()->subDays($daysAgo),
        ]);
    }
}
