<?php

namespace App\Http\Resources;

use App\Models\Block;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Block */
class BlockResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'trainer_id' => $this->trainer_id,
            'created_at' => $this->created_at,
            // 채팅 설정 "김민수 트레이너". 탈퇴한 트레이너도 이름이 있다
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
        ];
    }
}
