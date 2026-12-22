<?php

namespace App\Http\Resources;

use App\Models\TrainerBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TrainerBlock */
class TrainerBlockResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // 트레이너 경로라 차단된 회원 계정 id(user_id)는 내려보내지 않는다 (트레이너는 회원을 명부 행으로만 본다)
        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'created_at' => $this->created_at,
        ];
    }
}
