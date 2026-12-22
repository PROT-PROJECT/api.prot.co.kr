<?php

namespace App\Http\Resources;

use App\Models\LessonJournalExercise;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LessonJournalExercise */
class LessonJournalExerciseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'lesson_journal_id' => $this->lesson_journal_id,
            'routine_exercise_id' => $this->routine_exercise_id,
            'exercise_id' => $this->exercise_id,
            'comment' => $this->comment,
            'order' => $this->order,
            'exercise' => ExerciseResource::make($this->whenLoaded('exercise')),
            'sets' => LessonJournalSetResource::collection($this->whenLoaded('sets')),
            // 운동 카드, 작성 화면 운동 행의 무게와 횟수 (80kg 8rep). 트레이너가 수업일지에서 고친 값이 있으면 그 값이다. 기록한 세트를 실은 응답에만 넣는다
            'best_set' => $this->when($this->relationLoaded('sets'), fn () => $this->getBestSet()),
        ];
    }
}
