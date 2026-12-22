<?php

namespace App\Http\Resources;

use App\Models\Availability;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Availability */
class AvailabilityResource extends JsonResource
{
    // 주간 일정 API 두 개는 이 행이 아니라 날짜별로 펼친 칸을 내려준다 (Availability::getWeekCells)
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'center_id' => $this->center_id,
            'day' => $this->day,
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'repeat_type' => $this->repeat_type,
            'slot_minutes' => $this->slot_minutes,
            'started_on' => $this->started_on,
            'ended_on' => $this->ended_on,
            'created_at' => $this->created_at,
            // 등록 완료 모달의 센터 카드 (이름, 주소)
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
