<?php

namespace Database\Factories;

use App\Enums\MessageType;
use App\Models\Center;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Owner;
use App\Models\Trainer;

// 기본은 읽지 않은 글 메시지다. 보낸 사람을 주지 않으면 대화 트레이너, 트레이너가 없는 대화(대표와 회원)는 센터 대표다. 보낸 사람은 ->for($account, 'sender') 로 바꾼다
class MessageFactory extends BaseFactory
{
    protected $model = Message::class;

    private const BODIES = [
        '오늘 수업 너무 좋았어요! 감사합니다 🙏',
        '다음 수업 때 뵙겠습니다!',
        '내일 하체 운동 잊지 마세요',
        '스트레칭 영상 보내드릴게요.',
        '오늘 수업 시간 바꿀 수 있을까요?',
        '식단은 단백질 위주로 챙겨 주세요.',
    ];

    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            'sender_type' => fn (array $attributes) => Conversation::query()->find($attributes['conversation_id'])->trainer_id !== null
                ? (new Trainer())->getMorphClass()
                : (new Owner())->getMorphClass(),
            'sender_id' => function (array $attributes) {
                $conversation = Conversation::query()->find($attributes['conversation_id']);

                return $conversation->trainer_id ?? Center::withTrashed()->find($conversation->center_id)->owner_id;
            },
            'type' => MessageType::TEXT,
            'body' => $this->faker->randomElement(self::BODIES),
            'lesson_id' => null,
            'read_at' => null,
        ];
    }

    public function read(): static
    {
        return $this->state(fn () => ['read_at' => now()->format('Y-m-d H:i:s')]);
    }
}
