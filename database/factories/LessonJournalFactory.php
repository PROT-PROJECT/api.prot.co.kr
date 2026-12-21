<?php

namespace Database\Factories;

use App\Enums\BodyPart;
use App\Models\Lesson;
use App\Models\LessonJournal;

class LessonJournalFactory extends BaseFactory
{
    protected $model = LessonJournal::class;

    public function definition(): array
    {
        return [
            'lesson_id' => Lesson::factory()->inProgress(),
            'routine_id' => null,
            'body_part' => BodyPart::LOWER,
            'review' => null,
            'written_at' => null,
        ];
    }

    public function written(): static
    {
        return $this->state(fn () => [
            'review' => '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요. 다음 수업엔 데드리프트 중량을 올려볼게요.',
            'saved_at' => now()->format('Y-m-d H:i:s'),
            'written_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }
}
