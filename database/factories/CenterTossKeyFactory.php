<?php

namespace Database\Factories;

use App\Models\Center;
use App\Models\CenterTossKey;
use Illuminate\Support\Str;

class CenterTossKeyFactory extends BaseFactory
{
    protected $model = CenterTossKey::class;

    public function definition(): array
    {
        return [
            'center_id' => Center::factory(),
            'client_key' => CenterTossKey::CLIENT_KEY_PREFIX . Str::random(24),
            'secret_key' => CenterTossKey::SECRET_KEY_PREFIX . Str::random(24),
        ];
    }
}
