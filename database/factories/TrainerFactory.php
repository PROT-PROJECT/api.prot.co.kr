<?php

namespace Database\Factories;

use App\Enums\Gender;
use App\Models\Trainer;
use App\Models\TrainerProfile;
use Illuminate\Support\Collection;

class TrainerFactory extends BaseFactory
{
    protected $model = Trainer::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
            'contact' => $this->fakePhoneNumber(),
            'gender' => $this->faker->randomElement(Gender::getValues()),
            'trainer_code' => Trainer::generateTrainerCode(),
            'terms_agreed_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (Trainer $trainer) => TrainerProfile::query()->create(['trainer_id' => $trainer->id]));
    }

    public function withoutProfile(): static
    {
        return $this->newInstance(['afterCreating' => new Collection()]);
    }

    public function withdrawn(int $daysAgo = 1): static
    {
        return $this->state(fn () => [
            'deleted_at' => now()->subDays($daysAgo),
        ]);
    }
}
