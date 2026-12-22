<?php

namespace Database\Factories;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\User;

// 기본은 앱 계정과 이어진 명부 행이다. 이름과 휴대폰은 이어진 계정 값을 따른다
class CenterUserFactory extends BaseFactory
{
    protected $model = CenterUser::class;

    public function definition(): array
    {
        return [
            'center_id' => Center::factory(),
            'user_id' => User::factory(),
            'name' => fn (array $attributes) => $attributes['user_id'] ? User::withTrashed()->find($attributes['user_id'])->name : $this->faker->name(),
            'contact' => fn (array $attributes) => $attributes['user_id'] ? User::withTrashed()->find($attributes['user_id'])->contact : $this->fakePhoneNumber(),
            'email' => null,
            'joined_on' => today()->toDateString(),
            'linked_at' => fn (array $attributes) => $attributes['user_id'] ? now() : null,
        ];
    }

    // 대표가 추가해 앱 계정과 이어지지 않은 행 (대표 웹 연동필요)
    public function unlinked(): static
    {
        return $this->state([
            'user_id' => null,
            'linked_at' => null,
        ]);
    }
}
