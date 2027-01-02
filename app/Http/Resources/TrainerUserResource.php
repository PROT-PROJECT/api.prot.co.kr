<?php

namespace App\Http\Resources;

use App\Models\TrainerUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TrainerUser */
class TrainerUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // 담당이 끝난 회원의 메모는 트레이너에게만 감춘다. 대표는 본다
        $isOngoing = !$request->is('api/trainer/*') || TrainerUser::query()->whereKey($this->id)->whereOngoing()->exists();

        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'center_user_id' => $this->center_user_id,
            'source' => $this->source,
            // 지우지 않아 담당이 다시 이어지면 트레이너에게도 보인다
            'coaching_memo' => $isOngoing ? $this->coaching_memo : null,
            'is_memo_locked' => $isOngoing ? 0 : 1,
            'memo_updated_at' => $this->memo_updated_at,
            'can_message' => $this->whenHas('can_message'),
            'created_at' => $this->created_at,
            // 트레이너 기준 UserStatus. withUserStatusValues 로 읽은 응답에만 넣는다
            'status' => $this->whenHas('has_completed_lesson', fn () => $this->getUserStatus()),
            // 회원 목록 행 시각 "오늘 19:00" 과 회원 상세 "11번째". withActivityValues 로 읽은 응답에만 넣는다 (11)
            'last_activity_at' => $this->whenHas('last_activity_at'),
            'next_lesson_at' => $this->whenHas('next_lesson_at'),
            'lesson_number' => $this->whenHas('completed_lesson_count', fn () => $this->getLessonNumber()),
            // 트레이너 회원 상세의 오늘의 PT 카드. 없으면 null 이다
            'today_lesson' => LessonResource::make($this->whenLoaded('todayLesson')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            // 트레이너앱과 대표 웹 회원 리스트, 회원별 정보는 이름만 그려 연락처, 이메일을 내려주지 않는다 (정해야할것 11-O)
            'center_user' => $this->whenLoaded('centerUser', fn () => [
                'id' => $this->centerUser->id,
                'name' => $this->centerUser->name,
            ]),
        ];
    }
}
