<?php

namespace App\Models;

use App\Enums\PtProductType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class PtBookingOrder extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
        'purposes' => 'array',
    ];

    const NOT_FOUND_MESSAGE = '결제 주문을 찾을 수 없습니다.';

    const ALREADY_CONFIRMED_MESSAGE = '이미 결제를 마친 주문입니다.';

    const AMOUNT_MISMATCH_MESSAGE = '결제 금액이 주문 금액과 다릅니다.';

    const PRICE_CHANGED_MESSAGE = '상품 가격이 바뀌었습니다. 다시 예약해주세요.';

    const CLOSED_MESSAGE = '결제를 끝낸 주문입니다. 다시 예약해주세요.';

    const COUPON_UNUSABLE_MESSAGE = '고른 쿠폰을 쓸 수 없게 됐습니다. 다시 예약해주세요.';

    const NOT_APPROVED_MESSAGE = '결제가 끝나지 않았습니다. 다시 결제해주세요.';

    const UNKNOWN_RESULT_MESSAGE = '결제 결과를 확인하지 못했습니다. 결제됐다면 잠시 뒤 자동으로 취소됩니다. 다시 예약해주세요.';

    const UNCONFIRMED_GRACE_MINUTES = 10;

    const WAITING_EXPIRE_MINUTES = 60;

    public static function generateOrderId(): string
    {
        return 'PT' . Str::ulid();
    }

    public function scopeWhereResultUnknown(Builder $query): void
    {
        $query->whereNotNull('toss_payment_key')
            ->whereNull('confirmed_at')
            ->whereNull('closed_at')
            ->where('updated_at', '<=', now()->subMinutes(self::UNCONFIRMED_GRACE_MINUTES));
    }

    public function close(): void
    {
        $this->update(['closed_at' => now()->format('Y-m-d H:i:s')]);
    }

    public function getTossSecretKey(): string
    {
        if ($this->center_toss_key_id === null) {
            return (string) config('services.toss.secret_key');
        }

        return $this->centerTossKey->secret_key;
    }

    public function isOrderedBy(User $user): bool
    {
        return CenterUser::withTrashed()
            ->whereKey($this->center_user_id)
            ->where('user_id', $user->id)
            ->exists();
    }

    public function getCancelPolicyInput(Center $center): array
    {
        if ($this->cancel_policy === null) {
            $rule = $center->getCancelRule();

            return ['cancel_policy' => $rule['booking_cancel_policy'], 'cancel_hours' => $rule['booking_cancel_hours']];
        }

        return ['cancel_policy' => $this->cancel_policy, 'cancel_hours' => $this->cancel_hours];
    }

    public function toPtProductSnapshot(): PtProduct
    {
        return (new PtProduct())->forceFill([
            'id' => $this->pt_product_id,
            'center_id' => $this->center_id,
            'trainer_id' => $this->trainer_id,
            'type' => PtProductType::NORMAL,
            'name' => $this->order_name,
            'lesson_count' => $this->lesson_count,
            'lesson_minutes' => $this->lesson_minutes,
            'price' => $this->getProductPrice(),
            'valid_months' => $this->valid_months,
            'valid_days' => $this->valid_days,
        ]);
    }

    public function getProductPrice(): int
    {
        return (int) $this->amount + (int) $this->discount_amount;
    }

    public function userCoupon()
    {
        return $this->belongsTo(UserCoupon::class);
    }

    public function centerTossKey()
    {
        return $this->belongsTo(CenterTossKey::class)->withTrashed();
    }
}
