<?php

namespace App\Http\Resources;

use App\Models\Trainer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/*
 * 트레이너 계정에 프로필과 만족한 회원 수를 붙인 것 (06 회원 트레이너 목록, 상세, 트레이너 내 프로필).
 * 연락처와 트레이너 코드는 넣지 않는다 (정해야할것 00-19). 계정 값만 내려줄 때는 TrainerResource 를 쓴다
 */
/** @mixin Trainer */
class TrainerDetailResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'can_message' => $this->whenHas('can_message'),
            'gender' => $this->gender,
            // 대표 사진. 없으면 프론트가 이름 첫 글자 칸으로 그린다
            'img' => $this->img()->useMedia(),
            'trainer_profile' => TrainerProfileResource::make($this->trainerProfile),
            // 수업에 만족한 회원 수 (withSatisfiedUserCount, loadSatisfiedUserCount 로 읽은 응답). 카드 "♥ 128", 프로필 "128명의 회원님이 만족했어요"
            'satisfied_user_count' => (int) $this->satisfied_user_count,
            'top_keywords' => $this->when($this->topKeywords !== null, fn () => $this->topKeywords),
            'next_slots' => $this->when($this->nextSlots !== null, fn () => $this->nextSlots),
            // 퇴사하지 않은 소속 센터와 is_current (상세, 내 프로필에서만)
            'centers' => CenterTrainerResource::collection($this->whenLoaded('centerTrainers')),
        ];
    }
}
