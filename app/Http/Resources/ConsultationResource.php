<?php

namespace App\Http\Resources;

use App\Models\Consultation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/*
 * 상담 신청. 목록의 방문 시간, 패널의 날짜와 "19:00 - 20:00" 은 visited_at 으로, "어제", "3시간 전" 은 created_at 으로 프론트가 만든다.
 * 확인 패널은 누른 목록 행, 캘린더 칸의 값을 그린다
 */
/** @mixin Consultation */
class ConsultationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'center_user_id' => $this->center_user_id,
            'purpose' => $this->purpose,
            'visited_at' => $this->visited_at,
            'description' => $this->description,
            'status' => $this->status,
            'reject_reason' => $this->reject_reason,
            'answered_at' => $this->answered_at,
            'created_at' => $this->created_at,
            // 회원 신청 내역이 헬스장 이름을 그린다
            'center' => $this->whenLoaded('center', fn () => ['id' => $this->center->id, 'name' => $this->center->name]),
            // 신청한 회원. 탈퇴하거나 명부에서 지운 회원도 이름이 보인다. 대표 경로는 이어진 회원 계정(user, deleted_at 으로 탈퇴 구분)을 같이 싣는다
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
        ];
    }
}
