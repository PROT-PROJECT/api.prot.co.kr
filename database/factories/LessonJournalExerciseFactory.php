<?php

namespace Database\Factories;

use App\Models\Exercise;
use App\Models\LessonJournal;
use App\Models\LessonJournalExercise;

// 기본은 루틴 구성 운동 없이 더한 코멘트 없는 운동 행이다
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
