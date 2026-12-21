<?php

namespace Database\Factories;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\User;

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

    public function unlinked(): static
    {
        return $this->state([
            'user_id' => null,
            'linked_at' => null,
        ]);
    }
}
