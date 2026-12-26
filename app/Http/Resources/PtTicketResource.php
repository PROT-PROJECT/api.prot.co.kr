<?php

namespace App\Http\Resources;

use App\Models\PtTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PtTicket */
class PtTicketResource extends JsonResource
{
    // 목록과 관계로 싣는 자리에서는 withUsedCount() 로 used_count 를 같이 읽는다. 없으면 이용권마다 수업 수를 세는 쿼리가 하나씩 더 나간다
    public function toArray(Request $request): array
    {
        $usedCount = $this->getDeductedCount();

        return [
            'id' => $this->id,
            'center_user_id' => $this->center_user_id,
            'trainer_id' => $this->trainer_id,
            'name' => $this->name,
            'type' => $this->type,
            'lesson_count' => $this->lesson_count,
            'lesson_minutes' => $this->lesson_minutes,
            'price' => $this->price,
            'started_on' => $this->started_on,
            'expired_on' => $this->expired_on,
            'refunded_at' => $this->refunded_at,
            'used_count' => $usedCount,
            'remaining_count' => $this->getRemainingCount($usedCount),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
            'center' => CenterResource::make($this->whenLoaded('center')),
            // 대표 회원 표에서 결제를 남기지 않은 이용권(예약 수락으로 생긴 이용권)을 구분한다. 결제가 없으면 null 이다 (정해야할것 07-9)
            'payment' => PaymentResource::make($this->whenLoaded('payment')),
        ];
    }
}
