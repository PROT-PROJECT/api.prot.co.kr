<?php

namespace Database\Factories;

use App\Enums\InquiryType;
use App\Models\CenterUser;
use App\Models\Inquiry;
use Carbon\Carbon;

// 기본은 익명이 아닌 FACILITY 미응답 문의다. 센터는 명부 행 값을 따른다
class InquiryFactory extends BaseFactory
{
    protected $model = Inquiry::class;

    public function definition(): array
    {
        return [
            'center_user_id' => CenterUser::factory(),
            'center_id' => fn (array $attributes) => CenterUser::withTrashed()->find($attributes['center_user_id'])->center_id,
            'type' => InquiryType::FACILITY,
            'title' => '러닝머신 7번이 매번 멈춰요',
            'description' => '7번 러닝머신이 10분쯤 뛰면 갑자기 속도가 0으로 떨어지면서 멈춰요. 점검 부탁드립니다.',
            'is_anonymous' => 0,
            'answer' => null,
            'answered_at' => null,
        ];
    }

    public function anonymous(): static
    {
        return $this->state(['is_anonymous' => 1]);
    }

    // 대표가 답변한 문의. 답변 시각을 주지 않으면 지금이다
    public function answered(?Carbon $answeredAt = null): static
    {
        return $this->state(fn () => [
            'answer' => '확인 후 바로 점검했습니다. 불편 드려 죄송합니다.',
            'answered_at' => ($answeredAt ?? now())->format('Y-m-d H:i:s'),
        ]);
    }
}
