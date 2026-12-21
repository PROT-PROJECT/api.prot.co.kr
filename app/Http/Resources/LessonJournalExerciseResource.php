<?php

namespace App\Http\Resources;

use App\Models\LessonJournalExercise;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'best_set' => $this->when($this->relationLoaded('sets'), fn () => $this->getBestSet()),
        ];
    }
}
