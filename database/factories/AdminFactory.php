<?php

namespace Database\Factories;

use App\Enums\AdminRole;
use App\Models\Admin;

class AdminFactory extends BaseFactory
{
    protected $model = Admin::class;

    public function definition(): array
    {
        return [
            'email' => $this->faker->unique()->safeEmail(),
            'password' => '1234',
            'name' => $this->faker->name(),
            'role' => AdminRole::SUPER,
        ];
    }

    public function general(): static
    {
        return $this->state(['role' => AdminRole::GENERAL]);
    }

    public function settlement(): static
    {
        return $this->state(['role' => AdminRole::SETTLEMENT]);
    }
}
