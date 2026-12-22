<?php

namespace Database\Factories;

use App\Enums\ConsultationPurpose;
use App\Enums\ConsultationStatus;
use App\Models\CenterUser;
use App\Models\Consultation;
use Carbon\Carbon;

// 기본은 내일 10:00 PT 등록 미응답 상담이다. 센터는 명부 행 값을 따른다
class ConsultationFactory extends BaseFactory
{
    protected $model = Consultation::class;

    public function definition(): array
    {
        return [
            'center_user_id' => CenterUser::factory(),
            'center_id' => fn (array $attributes) => CenterUser::withTrashed()->find($attributes['center_user_id'])->center_id,
            'purpose' => ConsultationPurpose::PT,
            'visited_at' => today()->addDay()->setTime(10, 0)->format('Y-m-d H:i:s'),
            'description' => '혹시 PT 상담은 어떻게 하면 되나요?',
            'status' => ConsultationStatus::PENDING,
            'reject_reason' => null,
            'answered_at' => null,
        ];
    }

    public function visitingAt(Carbon $visitedAt): static
    {
        return $this->state(['visited_at' => $visitedAt->format('Y-m-d H:i:s')]);
    }

    public function accepted(): static
    {
        return $this->state(fn () => ['status' => ConsultationStatus::ACCEPTED, 'answered_at' => now()->format('Y-m-d H:i:s')]);
    }

    public function rejected(): static
    {
        return $this->state(fn () => [
            'status' => ConsultationStatus::REJECTED,
            'reject_reason' => '해당 시간에는 상담할 수 있는 직원이 없어요. 다른 시간으로 다시 신청해 주세요.',
            'answered_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }
}
