<?php

namespace Database\Factories;

use App\Models\ContactVerification;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;

class ContactVerificationFactory extends BaseFactory
{
    protected $model = ContactVerification::class;

    public function definition()
    {
        return [
            'contact' => '010' . $this->faker->numerify('########'),
            'account_type' => ContactVerification::getAccountType(User::class),
            'code' => (string) $this->faker->numberBetween(100000, 999999),
            'expires_at' => now()->addMinutes(ContactVerification::CODE_TTL_MINUTES),
        ];
    }

    public function forTrainer(): static
    {
        return $this->state(fn () => ['account_type' => ContactVerification::getAccountType(Trainer::class)]);
    }

    public function forOwner(): static
    {
        return $this->state(fn () => ['account_type' => ContactVerification::getAccountType(Owner::class)]);
    }

    public function verified(): static
    {
        return $this->state(fn () => ['verified_at' => now()]);
    }
}
