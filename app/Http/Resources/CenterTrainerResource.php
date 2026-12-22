<?php

namespace App\Http\Resources;

use App\Models\CenterTrainer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CenterTrainer */
class CenterTrainerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'trainer_id' => $this->trainer_id,
            'status' => $this->status,
            'joined_on' => $this->joined_on,
            // 보는 사람의 지금 센터면 1 (06 트레이너 상세, 내 프로필의 centers 에서만. 회원은 회원의 지금 센터, 트레이너는 트레이너의 지금 센터)
            'is_current' => $this->whenHas('is_current'),
            // 대표 트레이너 표 "3년차", 담당 회원 "30명", "+2", 1회 PT 매출 "1,800,000", "20건". withBoardValues 로 읽은 응답에만 넣는다 (11)
            'tenure_years' => $this->whenHas('user_count', fn () => $this->getTenureYears()),
            'user_count' => $this->whenHas('user_count'),
            'user_change_count' => $this->whenHas('user_count', fn () => $this->getUserChangeCount()),
            'single_pt_amount' => $this->whenHas('user_count', fn () => (int) $this->single_pt_amount),
            'single_pt_count' => $this->whenHas('single_pt_count'),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
