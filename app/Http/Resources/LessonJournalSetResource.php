<?php

namespace App\Http\Resources;

use App\Models\LessonJournalSet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LessonJournalSet */
class LessonJournalSetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'lesson_journal_exercise_id' => $this->lesson_journal_exercise_id,
            'routine_set_id' => $this->routine_set_id,
            // decimal 이 글자("82.5")로 나오지 않게 숫자로 내려준다
            'weight' => (float) $this->weight,
            'reps' => $this->reps,
            'created_at' => $this->created_at,
        ];
    }
}
