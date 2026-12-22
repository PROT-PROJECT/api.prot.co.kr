<?php

namespace Database\Factories;

use App\Enums\BodyPart;
use App\Models\Lesson;
use App\Models\LessonJournal;

// 기본은 진행 중 수업의 아직 쓰지 않은 하체 일지다 (루틴 없이). 루틴과 운동 행은 테스트가 붙인다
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

    // 작성완료한 일지 (회원에게 보인다). 작성완료는 저장과 보내기를 한 번에 해서 저장한 시각과 같다
    public function written(): static
    {
        return $this->state(fn () => [
            'review' => '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요. 다음 수업엔 데드리프트 중량을 올려볼게요.',
            'saved_at' => now()->format('Y-m-d H:i:s'),
            'written_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }
}
