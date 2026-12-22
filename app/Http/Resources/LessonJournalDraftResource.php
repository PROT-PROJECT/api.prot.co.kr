<?php

namespace App\Http\Resources;

use App\Models\LessonJournalDraft;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LessonJournalDraft */
class LessonJournalDraftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // 시트 한 줄의 운동 이름("바벨 백 스쿼트")과 요약. 줄바꿈은 프론트가 한 줄로 그린다
        [$exerciseName, $summary] = $this->getSummary();

        return [
            'id' => $this->id,
            'lesson_journal_id' => $this->lesson_journal_id,
            // 불러오기가 이 값으로 총평과 코멘트 칸을 채운다
            'content' => $this->content,
            'created_at' => $this->created_at,
            'exercise_name' => $exerciseName,
            'summary' => $summary,
        ];
    }
}
