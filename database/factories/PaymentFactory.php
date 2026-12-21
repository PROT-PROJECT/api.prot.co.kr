<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\CenterUser;
use App\Models\Payment;

class PaymentFactory extends BaseFactory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'center_user_id' => CenterUser::factory(),
            'center_id' => fn (array $attributes) => CenterUser::withTrashed()->find($attributes['center_user_id'])->center_id,
            'trainer_id' => null,
            'membership_id' => null,
            'pt_ticket_id' => null,
            'product_name' => '정기 3개월',
            'amount' => 240000,
            'method' => PaymentMethod::CARD,
            'installment_months' => 0,
            'status' => PaymentStatus::PAID,
            'paid_at' => now()->format('Y-m-d H:i:s'),
        ];
    }

    public function refunded(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => PaymentStatus::REFUNDED,
            'refunded_at' => now()->format('Y-m-d H:i:s'),
            'refund_amount' => $attributes['amount'],
        ]);
    }
}
