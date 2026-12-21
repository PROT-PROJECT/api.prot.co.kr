<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class LessonJournalDraft extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'content' => 'array',
    ];

    public function getSummary(): array
    {
        $draftExercises = collect($this->content['exercises'])->keyBy(fn (array $exercise) => (int) $exercise['id']);
        $orderedExercises = $this->lessonJournal->exercises->sortBy(fn (LessonJournalExercise $exercise) => [$exercise->order, $exercise->id]);

        $commentedExercise = $orderedExercises->first(fn (LessonJournalExercise $exercise) => filled($draftExercises->get($exercise->id)['comment'] ?? null));
        if ($commentedExercise !== null) {
            return [$commentedExercise->exercise->name, $draftExercises[$commentedExercise->id]['comment']];
        }

        $recordedExercise = $orderedExercises->first(fn (LessonJournalExercise $exercise) => isset($draftExercises->get($exercise->id)['weight']));
        if (blank($this->content['review']) && $recordedExercise !== null) {
            $record = $draftExercises[$recordedExercise->id];

            $weightText = (float) $record['weight'] === 0.0 ? '맨몸' : ((float) $record['weight']) . 'kg';

            return [$recordedExercise->exercise->name, "{$weightText}, {$record['reps']}회"];
        }

        return [null, $this->content['review'] ?? $this->content['link_url'] ?? null];
    }

    public function lessonJournal()
    {
        return $this->belongsTo(LessonJournal::class);
    }
}
