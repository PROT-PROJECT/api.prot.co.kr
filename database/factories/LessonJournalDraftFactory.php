<?php

namespace Database\Factories;

use App\Models\LessonJournal;
use App\Models\LessonJournalDraft;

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
