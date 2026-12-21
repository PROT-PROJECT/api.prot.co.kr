<?php

namespace Database\Factories;

use App\Models\User;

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

    public function withdrawn(int $daysAgo = 1): static
    {
        return $this->state(fn () => [
            'deleted_at' => now()->subDays($daysAgo),
        ]);
    }
}
