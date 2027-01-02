<?php

namespace Database\Factories;

use App\Models\Lesson;
use App\Models\Review;

/*
 * 기본은 완료 수업의 공개 리뷰, 답글 대기다. 센터, 쓴 회원, 받은 트레이너는 수업 값을 따른다 (12 후기 등록과 같다).
 * 수업 하나에 후기 하나라 lesson_id 를 주지 않으면 완료 수업을 새로 만든다
 */
class ReviewFactory extends BaseFactory
{
    protected $model = Review::class;

    private const CONTENTS = [
        '자세를 하나하나 꼼꼼하게 잡아주셔서 운동이 훨씬 편해졌어요.',
        '수업 시간 내내 집중해서 봐주셔서 만족스러워요.',
        '어깨 통증이 많이 줄었어요. 감사합니다!',
        '운동이 재미있어져서 빠지지 않고 나오게 돼요.',
        '식단까지 챙겨주셔서 체중 감량에 도움이 많이 됐어요.',
        '설명이 쉬워서 혼자 운동할 때도 따라 하기 좋아요.',
    ];

    private const REPLIES = [
        '좋은 후기 감사합니다! 다음 수업도 열심히 준비할게요.',
        '꾸준히 나와 주셔서 저도 힘이 나요. 계속 함께해요!',
        '말씀해 주신 부분 더 신경 써서 봐드릴게요.',
    ];

    public function definition(): array
    {
        return [
            'lesson_id' => Lesson::factory()->completed(),
            'center_id' => fn (array $attributes) => Lesson::query()->find($attributes['lesson_id'])->center_id,
            'center_user_id' => fn (array $attributes) => Lesson::query()->find($attributes['lesson_id'])->center_user_id,
            'trainer_id' => fn (array $attributes) => Lesson::query()->find($attributes['lesson_id'])->trainer_id,
            'content' => $this->faker->randomElement(self::CONTENTS),
            'reply' => null,
            'replied_at' => null,
            'is_private' => 0,
        ];
    }

    // 트레이너가 답글을 단 리뷰
    public function replied(): static
    {
        return $this->state(fn () => [
            'reply' => $this->faker->randomElement(self::REPLIES),
            'replied_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    // 나만 보기 리뷰 (회원 쪽 목록, 리뷰 수에서 빠진다)
    public function private(): static
    {
        return $this->state(['is_private' => 1]);
    }
}
