<?php

namespace Database\Factories;

use App\Models\LessonJournal;
use App\Models\LessonJournalDraft;

// 기본은 오늘 총평만 쓴 임시저장이다
class LessonJournalDraftFactory extends BaseFactory
{
    protected $model = LessonJournalDraft::class;

    public function definition(): array
    {
        return [
            'lesson_journal_id' => LessonJournal::factory(),
            'content' => [
                'review' => '스쿼트 폼이 안정됐어요.',
                'exercises' => [],
            ],
        ];
    }
}
