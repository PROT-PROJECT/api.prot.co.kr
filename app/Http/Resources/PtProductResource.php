<?php

namespace App\Http\Resources;

use App\Models\PtProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PtProduct */
class PtProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'type' => $this->type,
            'name' => $this->name,
            'subtitle' => $this->subtitle,
            'lesson_count' => $this->lesson_count,
            'lesson_minutes' => $this->lesson_minutes,
            'price' => $this->price,
            'valid_months' => $this->valid_months,
            'valid_days' => $this->valid_days,
            'is_visible' => $this->is_visible,
            'pause_rule' => $this->pause_rule,
            'order' => $this->order,
            'price_per_lesson' => $this->getPricePerLesson(),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            // 관리자 목록, 상세만 싣는다. 여러 센터에 소속된 트레이너의 같은 이름 상품을 구분한다
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
