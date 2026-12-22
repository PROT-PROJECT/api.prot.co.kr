<?php

namespace Database\Factories;

use App\Models\User;

/*
 * 회원 계정 (휴대폰으로 로그인해 이메일, 비밀번호가 없다).
 * 트레이너는 trainers (TrainerFactory), 대표는 owners (OwnerFactory), 관리자는 admins (AdminFactory) 에 따로 있다
 */
class UserFactory extends BaseFactory
{
    protected $model = User::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
            'contact' => $this->fakePhoneNumber(),
            'terms_agreed_at' => now(),
        ];
    }

    // 며칠 전에 탈퇴한 계정 (7일 재가입 막기, 계정 복구 확인)
    public function withdrawn(int $daysAgo = 1): static
    {
        return $this->state(fn () => [
            'deleted_at' => now()->subDays($daysAgo),
        ]);
    }
}
