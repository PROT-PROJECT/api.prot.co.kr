<?php

namespace Tests\Models;

use App\Models\BaseModel;

class NotifiableItem extends BaseModel
{
    const MORPH_TYPE = 'notifiable_item';

    public static function withId(int $id): static
    {
        return (new static())->forceFill(['id' => $id]);
    }
}
