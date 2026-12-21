<?php

namespace App\Models;

use App\Enums\SubscriptionPaymentStatus;
use App\Traits\FiltersByDays;
use App\Utils\MathUtils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class SubscriptionPayment extends BaseModel
{
    use FiltersByDays;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    const CONFIRM_AFTER_MINUTES = 2;

    const FAILURE_MESSAGE_MAX_LENGTH = 500;

    const ALREADY_REFUNDED_MESSAGE = '이미 환불한 결제입니다.';

    const NOT_PAID_MESSAGE = '결제가 완료된 이용요금만 환불할 수 있습니다.';

    const REFUND_EXCEEDED_MESSAGE = '환불 금액은 결제 금액보다 클 수 없습니다.';

    public static function generateOrderId(): string
    {
        return 'SB' . Str::ulid();
    }

    public function scopeWhereConfirmable(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), SubscriptionPaymentStatus::CONFIRMING)
            ->where($query->qualifyColumn('created_at'), '<=', now()->subMinutes(self::CONFIRM_AFTER_MINUTES)->format('Y-m-d H:i:s'));
    }

    public function getRefundRejectedMessage(): ?string
    {
        return match ($this->status) {
            SubscriptionPaymentStatus::PAID => null,
            SubscriptionPaymentStatus::REFUNDED => self::ALREADY_REFUNDED_MESSAGE,
            default => self::NOT_PAID_MESSAGE,
        };
    }

    public static function getAmountsOf(int $supplyAmount): array
    {
        $taxAmount = MathUtils::getTaxOfSupply($supplyAmount);

        return [
            'supply_amount' => $supplyAmount,
            'tax_amount' => $taxAmount,
            'amount' => $supplyAmount + $taxAmount,
        ];
    }

    public function subscription()
    {
        return $this->belongsTo(CenterSubscription::class, 'center_subscription_id');
    }
}
