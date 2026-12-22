<?php

namespace App\Models;

use App\Enums\SubscriptionPaymentStatus;
use App\Traits\FiltersByDays;
use App\Utils\MathUtils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/*
 * 센터 이용요금 결제 (고객 답 12-14). 결제를 시도할 때마다 한 행이고 결제, 확인, 환불은 App\Services\SubscriptionBilling 이 한다.
 * 토스페이먼츠를 부르기 전에 CONFIRMING 으로 먼저 저장한다. 답을 받지 못하거나 그 사이 서버가 멈춰도 주문번호(order_id)로 조회해 끝낼 수 있다.
 * 관리자가 만들거나 고치거나 지우지 않는다. 환불도 행을 지우지 않고 status 로 남긴다
 */
class SubscriptionPayment extends BaseModel
{
    use FiltersByDays;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 결제를 요청하고 이만큼 지나도 확인 중이면 토스페이먼츠에 조회한다. 자동결제 승인은 60초까지 걸린다 (TossBilling::CHARGE_TIMEOUT_SECONDS)
    const CONFIRM_AFTER_MINUTES = 2;

    const FAILURE_MESSAGE_MAX_LENGTH = 500;

    const ALREADY_REFUNDED_MESSAGE = '이미 환불한 결제입니다.';

    const NOT_PAID_MESSAGE = '결제가 완료된 이용요금만 환불할 수 있습니다.';

    const REFUND_EXCEEDED_MESSAGE = '환불 금액은 결제 금액보다 클 수 없습니다.';

    // 토스페이먼츠 orderId 는 영문 대소문자, 숫자, -, _ 6 ~ 64자다. 추측할 수 없게 ULID 에 접두어를 붙인다 (PT 예약 결제는 PT, 이용요금은 SB)
    public static function generateOrderId(): string
    {
        return 'SB' . Str::ulid();
    }

    // 토스페이먼츠의 답을 받지 못해 조회할 결제
    public function scopeWhereConfirmable(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), SubscriptionPaymentStatus::CONFIRMING)
            ->where($query->qualifyColumn('created_at'), '<=', now()->subMinutes(self::CONFIRM_AFTER_MINUTES)->format('Y-m-d H:i:s'));
    }

    // 지금 환불할 수 없는 이유. 환불할 수 있으면 null 이다. 한 결제는 한 번만 환불한다 (PT 결제 환불과 같다)
    public function getRefundRejectedMessage(): ?string
    {
        return match ($this->status) {
            SubscriptionPaymentStatus::PAID => null,
            SubscriptionPaymentStatus::REFUNDED => self::ALREADY_REFUNDED_MESSAGE,
            default => self::NOT_PAID_MESSAGE,
        };
    }

    // 이 공급가액으로 결제할 금액 칸 (공급가액, 부가세, 합계)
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
