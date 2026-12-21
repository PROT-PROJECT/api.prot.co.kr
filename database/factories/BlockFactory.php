<?php

namespace Database\Factories;

use App\Models\Block;
use App\Models\Trainer;
use App\Models\User;

class BlockFactory extends BaseFactory
{
    protected $model = Block::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'trainer_id' => Trainer::factory(),
        ];
    }
}
