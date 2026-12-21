<?php

namespace App\Http\Resources;

use App\Models\LessonJournalDraft;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LessonJournalDraftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        [$exerciseName, $summary] = $this->getSummary();

        return [
            'id' => $this->id,
            'lesson_journal_id' => $this->lesson_journal_id,
            'content' => $this->content,
            'created_at' => $this->created_at,
            'exercise_name' => $exerciseName,
            'summary' => $summary,
        ];
    }
}
