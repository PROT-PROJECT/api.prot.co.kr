<?php

namespace App\Http\Resources;

use App\Models\LessonJournal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'link_url' => $isHiddenUntilSent ? null : $this->link_url,
            'saved_at' => $this->when(!$isHiddenUntilSent, $this->saved_at),
            'written_at' => $this->written_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'exercises' => $this->whenLoaded('exercises', fn () => $isHiddenUntilSent
                ? $this->exercises->map(fn ($journalExercise) => [...LessonJournalExerciseResource::make($journalExercise)->resolve($request), 'comment' => null])
                : LessonJournalExerciseResource::collection($this->exercises)),
            'routine' => RoutineResource::make($this->whenLoaded('routine')),
            'current_routine_set_id' => $this->when($this->relationLoaded('routine'), fn () => $this->getCurrentRoutineSetId()),
            'drafts_count' => $this->whenCounted('drafts'),
            'total_volume' => $this->when($this->relationLoaded('sets'), fn () => $this->getTotalVolume()),
            'lesson' => LessonResource::make($this->whenLoaded('lesson')),
        ];
    }
}
