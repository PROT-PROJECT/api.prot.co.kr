<?php

namespace App\Traits;

use App\Http\Resources\CenterResource;
use App\Models\Owner;

trait RespondsCurrentCenter
{
    protected function getCurrentCenterFields(): array
    {
        return [
            'center_id' => $this->getRespondedCenterId(),
            'center' => $this->when($this->resource->relationLoaded('center'), fn () => CenterResource::make($this->getRespondedCenter())),
            'unavailable_center' => $this->when(
                !$this->resource instanceof Owner && $this->resource->is(auth()->user()),
                fn () => $this->getUnavailableCenter()?->only(['id', 'name']),
            ),
        ];
    }
}
