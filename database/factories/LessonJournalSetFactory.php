<?php

namespace Database\Factories;

use App\Models\LessonJournalExercise;
use App\Models\LessonJournalSet;

// 기본은 루틴 세트를 가리키지 않는 80kg 8회 기록이다 (세트 설정 화면 SET 3)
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
