<?php

namespace App\Http\Resources;

use App\Models\LessonJournalSet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LessonJournalSetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'lesson_journal_exercise_id' => $this->lesson_journal_exercise_id,
            'routine_set_id' => $this->routine_set_id,
            'weight' => (float) $this->weight,
            'reps' => $this->reps,
            'created_at' => $this->created_at,
        ];
    }
}
