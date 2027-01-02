<?php

namespace App\Http\Resources;

use App\Models\LessonJournal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LessonJournal */
class LessonJournalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if ($request->is('api/admin/*')) {
            return [
                'id' => $this->id,
                'lesson_id' => $this->lesson_id,
                'written_at' => $this->written_at,
            ];
        }

        $isHiddenUntilSent = $this->written_at === null && !$request->is('api/trainer/*');

        return [
            'id' => $this->id,
            'lesson_id' => $this->lesson_id,
            'routine_id' => $this->routine_id,
            'body_part' => $this->body_part,
            'review' => $isHiddenUntilSent ? null : $this->review,
            // 수업일지에 붙인 외부 링크 주소 (추가 PT 일지 링크 시트). 미리보기는 링크 미리보기 API 로 받는다
            'link_url' => $isHiddenUntilSent ? null : $this->link_url,
            // 트레이너가 저장한 시각. 지난 수업 기록은 저장만 하고 회원에게 보내기(written_at)는 따로 한다
            'saved_at' => $this->when(!$isHiddenUntilSent, $this->saved_at),
            'written_at' => $this->written_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'exercises' => $this->whenLoaded('exercises', fn () => $isHiddenUntilSent
                ? $this->exercises->map(fn ($journalExercise) => [...LessonJournalExerciseResource::make($journalExercise)->resolve($request), 'comment' => null])
                : LessonJournalExerciseResource::collection($this->exercises)),
            // 수업 진행 중 화면의 운동 번호, 운동 이름, 세트 진행 카드와 목표값 (트레이너 수업 상세)
            'routine' => RoutineResource::make($this->whenLoaded('routine')),
            // 진행 중 화면의 지금 세트 "SET 3 입력". 수업 루틴을 실은 트레이너 수업 상세에만 넣는다
            'current_routine_set_id' => $this->when($this->relationLoaded('routine'), fn () => $this->getCurrentRoutineSetId()),
            // 작성 화면 시계 아이콘의 붉은 점
            'drafts_count' => $this->whenCounted('drafts'),
            // 11 회원 상세 PT 내역 "총 6,840 kg". 기록한 세트(sets)를 실은 트레이너 수업 목록에만 넣는다
            'total_volume' => $this->when($this->relationLoaded('sets'), fn () => $this->getTotalVolume()),
            // 관리자 수업일지 목록, 03 대표 대시보드 (lesson.center_user, lesson.trainer)
            'lesson' => LessonResource::make($this->whenLoaded('lesson')),
        ];
    }
}
