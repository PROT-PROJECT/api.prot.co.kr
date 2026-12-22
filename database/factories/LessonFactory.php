<?php

namespace Database\Factories;

use App\Enums\LessonStatus;
use App\Models\Lesson;
use App\Models\PtTicket;

// 기본은 내일 10시 예정 수업이다. 센터, 회원, 트레이너는 이용권 값을 따른다
class LessonFactory extends BaseFactory
{
    protected $model = Lesson::class;

    public function definition(): array
    {
        $scheduledStartedAt = today()->addDay()->setTime(10, 0);

        return [
            'pt_ticket_id' => PtTicket::factory(),
            'center_id' => fn (array $attributes) => PtTicket::withTrashed()->find($attributes['pt_ticket_id'])->center_id,
            'center_user_id' => fn (array $attributes) => PtTicket::withTrashed()->find($attributes['pt_ticket_id'])->center_user_id,
            'trainer_id' => fn (array $attributes) => PtTicket::withTrashed()->find($attributes['pt_ticket_id'])->trainer_id,
            'round' => 1,
            'scheduled_started_at' => $scheduledStartedAt->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => $scheduledStartedAt->copy()->addHour()->format('Y-m-d H:i:s'),
            'status' => LessonStatus::SCHEDULED,
        ];
    }

    public function inProgress(): static
    {
        return $this->state(fn () => [
            'scheduled_started_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => now()->addMinutes(50)->format('Y-m-d H:i:s'),
            'started_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
            'status' => LessonStatus::IN_PROGRESS,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'scheduled_started_at' => today()->subDay()->setTime(10, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->subDay()->setTime(11, 0)->format('Y-m-d H:i:s'),
            'started_at' => today()->subDay()->setTime(10, 0)->format('Y-m-d H:i:s'),
            'ended_at' => today()->subDay()->setTime(10, 58)->format('Y-m-d H:i:s'),
            'status' => LessonStatus::COMPLETED,
        ]);
    }

    public function canceled(): static
    {
        return $this->state(['status' => LessonStatus::CANCELED]);
    }

    // 회원이 수업 시작 24시간 안에 취소한 수업. 이용권 횟수를 쓴 것으로 센다 (07 승인 뒤 취소)
    public function lateCanceled(): static
    {
        return $this->state(['status' => LessonStatus::CANCELED, 'is_late_canceled' => 1]);
    }
}
