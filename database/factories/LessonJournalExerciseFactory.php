<?php

namespace Database\Factories;

use App\Models\Exercise;
use App\Models\LessonJournal;
use App\Models\LessonJournalExercise;

class LessonJournalExerciseFactory extends BaseFactory
{
    protected $model = LessonJournalExercise::class;

    public function definition(): array
    {
        return [
            'lesson_journal_id' => LessonJournal::factory(),
            'routine_exercise_id' => null,
            'exercise_id' => Exercise::factory(),
            'comment' => null,
        ];
    }
}
