<?php

namespace Database\Factories;

use App\Models\LessonJournalExercise;
use App\Models\LessonJournalSet;

class LessonJournalSetFactory extends BaseFactory
{
    protected $model = LessonJournalSet::class;

    public function definition(): array
    {
        return [
            'lesson_journal_exercise_id' => LessonJournalExercise::factory(),
            'routine_set_id' => null,
            'weight' => 80,
            'reps' => 8,
        ];
    }
}
