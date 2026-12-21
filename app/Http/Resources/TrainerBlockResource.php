<?php

namespace App\Http\Resources;

use App\Models\TrainerBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TrainerBlockResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'created_at' => $this->created_at,
        ];
    }
}
