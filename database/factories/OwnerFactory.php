<?php

namespace Database\Factories;

use App\Models\Owner;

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

    public function withdrawn(int $daysAgo = 1): static
    {
        return $this->state(fn () => [
            'deleted_at' => now()->subDays($daysAgo),
        ]);
    }
}
