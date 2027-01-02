<?php

namespace App\Models;

use App\Enums\PtProductType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/*
 * 회원앱 PT 예약 신청의 결제 주문 (사용자 지시 11-30, 정해야할것 00-5).
 * 결제 상품(PtProduct::requiresAppPayment)을 신청할 때 결제창을 띄우기 전에 서버가 금액, 상품 값, 신청할 일정을 정해둔다.
 * 결제 승인(POST /api/pt-bookings/orders/confirm)은 결제창이 돌려준 금액이 이 주문 금액과 같은지 보고, 이 값으로 신청을 만든다 (화면이 보낸 금액을 믿지 않는다).
 * 수락은 이 주문의 상품 값(toPtProductSnapshot)으로 이용권을 만든다. 결제한 뒤 상품을 고쳐도 결제한 값의 이용권이 생긴다.
 * 승인 전에 결제창이 돌려준 결제 키(toss_payment_key)를 남기고, 승인해 신청을 만들면 pt_booking_id, confirmed_at 을 채운다. 결제창을 닫은 주문은 승인 없이 남는다.
 * 승인했지만 신청으로 남기지 못해 토스 결제를 취소했거나 승인되지 않은 것을 확인하면 closed_at 을 채운다.
 * 결제 키가 있는데 둘 다 없으면 결과를 모르는 결제라 payments:close-unconfirmed-orders 가 토스에 물어 끝낸다.
 * 운영서버는 주문을 만들 때 센터의 토스페이먼츠 키(center_toss_key_id)를 남긴다. 회원앱 결제창은 그 키의 클라이언트 키로 띄우고, 승인, 조회, 취소와 환불은 그 키의 시크릿 키로 한다.
 *   대표가 결제 중이나 결제 뒤에 키를 바꾸거나 등록을 해제해도 그 주문은 결제한 상점의 키를 쓴다 (사용자 결정 12-11)
 *   로컬과 개발서버는 키를 남기지 않고 .env 의 토스 테스트 키로 결제한다 (사용자 지시 12-11, Center::getPaymentTossKeyId)
 */
class PtBookingOrder extends BaseModel
{
    protected $guarded = ['id'];

    // 운동 목적은 PtPurpose 값 배열이다 (예약 신청과 같다)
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

    // 토스에 연결하지 못해 승인됐는지 모르고 취소도 하지 못했다. 승인된 결제는 payments:close-unconfirmed-orders 가 취소한다
    const UNKNOWN_RESULT_MESSAGE = '결제 결과를 확인하지 못했습니다. 결제됐다면 잠시 뒤 자동으로 취소됩니다. 다시 예약해주세요.';

    // 결과를 모르는 주문을 끝내는 명령이 이 시간(분) 동안 고치지 않은 주문만 본다. 승인 중인 주문(토스 응답 대기 30초)을 집지 않는다
    const UNCONFIRMED_GRACE_MINUTES = 10;

    // 아직 승인 전인(READY, IN_PROGRESS) 결제를 끝난 것으로 보는 시간(분). 승인하지 않은 결제는 토스가 만료한다
    const WAITING_EXPIRE_MINUTES = 60;

    // 토스페이먼츠 orderId 는 영문 대소문자, 숫자, -, _ 6 ~ 64자다. 추측할 수 없게 ULID 에 접두어를 붙인다
    public static function generateOrderId(): string
    {
        return 'PT' . Str::ulid();
    }

    // 결제 키를 남겼지만 승인도 끝냄도 없고 한동안 고치지 않은 주문 (결과를 모르는 결제. payments:close-unconfirmed-orders)
    public function scopeWhereResultUnknown(Builder $query): void
    {
        $query->whereNotNull('toss_payment_key')
            ->whereNull('confirmed_at')
            ->whereNull('closed_at')
            ->where('updated_at', '<=', now()->subMinutes(self::UNCONFIRMED_GRACE_MINUTES));
    }

    // 승인하지 않고 끝낸다 (토스 결제를 취소했거나 승인되지 않은 것을 확인했다)
    public function close(): void
    {
        $this->update(['closed_at' => now()->format('Y-m-d H:i:s')]);
    }

    /*
     * 이 주문을 승인, 조회, 취소할 토스페이먼츠 시크릿 키. 주문을 만들 때 남긴 센터 키다 (등록을 해제한 키 포함).
     * 센터 키가 없는 주문(로컬과 개발서버의 주문, 운영서버에서 센터 키 기능(12-11) 전에 만든 주문)은 .env 의 TOSS_SECRET_KEY(토스 문서 테스트 키)로 결제했으므로 그 키를 쓴다
     */
    public function getTossSecretKey(): string
    {
        if ($this->center_toss_key_id === null) {
            return (string) config('services.toss.secret_key');
        }

        return $this->centerTossKey->secret_key;
    }

    // 주문한 회원(명부 행의 앱 계정)인지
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
