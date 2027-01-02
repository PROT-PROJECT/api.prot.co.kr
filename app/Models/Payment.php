<?php

namespace App\Models;

use App\Exceptions\TossPaymentException;
use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PtBookingStatus;
use App\Services\TossPayments;
use App\Traits\FiltersByDays;
use App\Utils\MathUtils;
use Carbon\Carbon;
use Throwable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

// 결제 기록. 금액은 서버가 상품 가격으로 정하고, 관리자가 고치거나 지우지 않는다. 환불도 행을 지우지 않고 status 로 남긴다
class Payment extends BaseModel
{
    use FiltersByDays, HasFactory;

    // 할부 개월. 0 은 일시불이고 2 ~ 12 개월은 카드만 고른다 (정해야할것 11-N)
    const INSTALLMENT_MONTHS = [0, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];

    const CARD_ONLY_INSTALLMENT_MESSAGE = '할부는 카드 결제만 고를 수 있습니다.';

    // 신청을 반려하거나 회원이 취소해 토스 결제를 취소할 때 토스에 남기는 사유
    const BOOKING_REJECTED_REFUND_REASON = 'PT 예약 신청 반려';

    const BOOKING_EXPIRED_REFUND_REASON = 'PT 예약 신청 승인 마감';

    const BOOKING_CANCELED_REFUND_REASON = 'PT 예약 신청 취소';

    // 토스에서 승인했지만 신청으로 남기지 않은 결제 (끝나지 않은 결제, 받지 않는 수단, 승인 사이 마감된 시간, 저장 실패)
    const BOOKING_NOT_SAVED_REFUND_REASON = 'PT 예약 신청 실패';

    const OWNER_REFUND_REASON = '헬스장 환불';

    const ALREADY_REFUNDED_MESSAGE = '이미 환불한 결제입니다.';

    // 영수증은 토스페이먼츠가 발급한 것을 보여준다. 대표가 기록한 현장 결제는 토스 결제가 아니라 영수증이 없다 (사용자 결정 12-14, 정해야할것 10-B6)
    const NOT_TOSS_PAYMENT_RECEIPT_MESSAGE = '회원앱에서 결제한 결제만 영수증을 출력할 수 있습니다.';

    const RECEIPT_NOT_FOUND_MESSAGE = '토스페이먼츠에 발급된 영수증이 없습니다.';

    const PENDING_BOOKING_REFUND_MESSAGE = '아직 수락하지 않은 예약 신청의 결제입니다. 트레이너가 반려하거나 회원이 신청을 취소하면 전액 환불됩니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 할부를 받을 수 없는 이유. 할부(2 ~ 12개월)는 카드 결제만 고른다 (정해야할것 11-N). 대표 회원 등록과 결제 기록 남기기가 같이 쓴다. 받을 수 있으면 null
    public static function getInstallmentRejectedMessage(?string $method, int $installmentMonths): ?string
    {
        return $installmentMonths > 0 && $method !== PaymentMethod::CARD ? self::CARD_ONLY_INSTALLMENT_MESSAGE : null;
    }

    /*
     * 대표가 받은 현장 결제를 남긴다 (11 대표 회원 등록, 정해야할것 07-9 예약 수락으로 생긴 이용권). 0원(무료 체험)은 남기지 않고 null 이다 (정해야할것 11-P).
     * 금액과 상품명은 회원권, 이용권의 산 때 값이고, PT 결제의 트레이너는 이용권의 담당 트레이너다 (10 다른 묶음 6). 회원권 결제는 트레이너가 없다
     */
    public static function createPaid(Membership|PtTicket $item, string $method, int $installmentMonths): ?static
    {
        if ((int) $item->price === 0) {
            return null;
        }

        return static::query()->create([
            'center_id' => $item->center_id,
            'center_user_id' => $item->center_user_id,
            'trainer_id' => $item instanceof PtTicket ? $item->trainer_id : null,
            'membership_id' => $item instanceof Membership ? $item->id : null,
            'pt_ticket_id' => $item instanceof PtTicket ? $item->id : null,
            'product_name' => $item->name,
            'amount' => $item->price,
            'method' => $method,
            'installment_months' => $installmentMonths,
            'status' => PaymentStatus::PAID,
            'paid_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    /*
     * 회원앱 PT 예약 신청 때 토스페이먼츠로 받은 결제를 남긴다 (사용자 지시 11-30, 정해야할것 00-5).
     * 금액과 상품명은 서버 주문(PtBookingOrder) 값이고, 수락해 이용권이 생기면 pt_ticket_id 를 잇는다 (linkPtTicket).
     * 결제 방식은 승인 응답의 수단(카드 CARD, 계좌이체 TRANSFER, 간편결제 EASY_PAY. TossPayments::getPaymentMethod)이다. 할부는 카드 결제만 남기고(정해야할것 11-N) 카드 할부 개월이다 (없으면 일시불 0).
     * 부르는 쪽이 받는 수단인지 먼저 확인한다
     */
    public static function createTossPaid(PtBooking $ptBooking, PtBookingOrder $order, array $tossPayment): static
    {
        $method = TossPayments::getPaymentMethod($tossPayment);

        return static::query()->create([
            'center_id' => $ptBooking->center_id,
            'center_user_id' => $ptBooking->center_user_id,
            'trainer_id' => $ptBooking->trainer_id,
            'pt_booking_id' => $ptBooking->id,
            'product_name' => $order->order_name,
            'amount' => $order->amount,
            'user_coupon_id' => $order->user_coupon_id,
            'discount_amount' => $order->discount_amount,
            'method' => $method,
            'installment_months' => $method === PaymentMethod::CARD ? (int) data_get($tossPayment, 'card.installmentPlanMonths', 0) : 0,
            'status' => PaymentStatus::PAID,
            'toss_payment_key' => $tossPayment['paymentKey'],
            'toss_order_id' => $order->order_id,
            'paid_at' => Carbon::parse($tossPayment['approvedAt'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
        ]);
    }

    // 신청 때 결제한 신청을 수락해 이용권이 생기면 그 결제에 이용권을 잇는다. 대표 결제 내역 환불이 이용권과 예정 수업을 같이 끝낸다 (Payment::refund)
    public static function linkPtTicket(PtBooking $ptBooking, PtTicket $ptTicket): void
    {
        static::query()
            ->where('pt_booking_id', $ptBooking->id)
            ->where('status', PaymentStatus::PAID)
            ->update(['pt_ticket_id' => $ptTicket->id]);
    }

    // 토스페이먼츠로 받은 결제인지 (대표가 기록한 현장 결제는 토스 결제 키가 없다)
    public function isTossPayment(): bool
    {
        return $this->toss_payment_key !== null;
    }

    /*
     * 토스페이먼츠가 발급한 영수증 (대표 결제 내역의 영수증 출력). 카드는 매출전표, 계좌이체는 현금영수증(신청한 경우)이나 결제내역 확인서다. 발급된 영수증이 없으면 null 이다.
     * 토스는 영수증 주소(receipt_url)를 열면 거래 당사자인지 먼저 확인한다. 그 인증 화면에 넣을 값을 같이 돌려준다 (https://www.tosspayments.com/blog/articles/53361)
     *   카드는 승인번호, 계좌이체는 은행, 간편결제는 간편결제사(카드로 결제했으면 승인번호도), 현금영수증은 발급 번호이고, 결제 금액과 결제일을 함께 넣는다. 해당하지 않는 값은 null 이다
     * 결제 주문의 키로 조회해서 대표가 그 뒤 센터 키를 바꾸거나 해제했어도 조회된다. 토스가 실패로 답하면 TossPaymentException 을 던진다
     */
    public function getTossReceipt(): ?array
    {
        $tossPayment = TossPayments::find($this->tossOrder->getTossSecretKey(), $this->toss_payment_key);
        $receiptUrl = data_get($tossPayment, 'receipt.url');

        if ($receiptUrl === null) {
            return null;
        }

        return [
            'receipt_url' => $receiptUrl,
            'card_approval_number' => data_get($tossPayment, 'card.approveNo'),
            'bank_name' => TossPayments::getBankName($tossPayment),
            'easy_pay_provider' => data_get($tossPayment, 'easyPay.provider'),
            'cash_receipt_number' => data_get($tossPayment, 'cashReceipt.issueNumber'),
        ];
    }

    // 환불 금액의 부가세 (거래명세서 환불 줄). 결제 부가세에서 환불하고 남은 금액의 부가세를 빼서, 두 줄의 합계가 남은 금액의 부가세와 맞게 한다. 환불하지 않았으면 null 이다
    public function getRefundTaxAmount(): ?int
    {
        if ($this->refund_amount === null) {
            return null;
        }

        return MathUtils::getTaxAmount($this->amount) - MathUtils::getTaxAmount($this->amount - $this->refund_amount);
    }

    /*
     * 지금 환불할 수 없는 이유. 환불할 수 있으면 null 이다 (대표 결제 내역 환불과 그 표의 is_refundable 이 같이 쓴다).
     * 아직 수락하지 않은 신청의 결제는 반려나 회원 취소로 전액 환불되므로 대표가 환불하지 않는다 (환불한 뒤 수락돼 이용권이 생기지 않게)
     */
    public function getRefundRejectedMessage(): ?string
    {
        if ($this->status === PaymentStatus::REFUNDED) {
            return self::ALREADY_REFUNDED_MESSAGE;
        }

        if ($this->pt_booking_id !== null && $this->ptBooking && $this->ptBooking->status === PtBookingStatus::PENDING) {
            return self::PENDING_BOOKING_REFUND_MESSAGE;
        }

        return null;
    }

    /*
     * 환불로 남기고, 토스페이먼츠 결제면 같은 금액으로 토스 결제를 취소한다 (대표 결제 내역 환불, 신청 반려와 회원 취소의 전액 환불).
     * 부르는 쪽이 트랜잭션 안에서 이 결제 행을 잡고 확인한 뒤 마지막에 부른다. 토스 취소가 실패하면 TossPaymentException 으로 롤백된다
     */
    public function refundWithToss(int $refundAmount, string $cancelReason): void
    {
        $this->refund($refundAmount);

        // 결제 주문의 키로 취소한다. 대표가 그 뒤 센터 키를 바꿨어도 결제한 상점의 키다
        if ($this->isTossPayment()) {
            TossPayments::cancel($this->tossOrder->getTossSecretKey(), $this->toss_payment_key, $cancelReason, $refundAmount);
        }
    }

    /*
     * 신청 때 결제한 신청을 수락 전에 반려하거나 회원이 취소하면 그 결제를 전액 환불한다 (refundWithToss).
     * 부르는 쪽이 신청 행을 잡은 트랜잭션 안에서, 신청 상태를 바꾼 뒤 마지막에 부른다.
     * 결제가 없는 신청(무료 체험, 다회권, 결제 기능 전의 신청)은 아무것도 하지 않는다
     */
    public static function refundForBooking(PtBooking $ptBooking, string $cancelReason): void
    {
        $payment = static::query()
            ->where('pt_booking_id', $ptBooking->id)
            ->where('status', PaymentStatus::PAID)
            ->lockForUpdate()
            ->first();

        if (!$payment) {
            return;
        }

        $payment->refundWithToss((int) $payment->amount, $cancelReason);
    }

    /*
     * 신청의 결제 취소가 실패해 롤백한 뒤에 부른다. 결제는 PAID 로 남고 마지막 실패만 남긴다.
     * 결제 취소 말고 다른 이유로 실패한 것은 남기지 않는다
     */
    public static function recordRefundFailure(PtBooking $ptBooking, Throwable $exception): void
    {
        if (!$exception instanceof TossPaymentException) {
            return;
        }

        static::query()
            ->where('pt_booking_id', $ptBooking->id)
            ->where('status', PaymentStatus::PAID)
            ->update(['refund_failed_at' => now()->format('Y-m-d H:i:s'), 'refund_failure' => mb_substr($exception->getMessage(), 0, 500)]);
    }

    public function scopePaidWithin(Builder $query, ?string $startedOn, ?string $endedOn): void
    {
        $query->whereWithinDays('paid_at', $startedOn, $endedOn);
    }

    // 환불한 시각이 이 날짜 범위 안이다 (결제 내역 환불 카드는 결제 시각이 아니라 환불한 시각으로 거른다, 정해야할것 10-B4)
    public function scopeRefundedWithin(Builder $query, ?string $startedOn, ?string $endedOn): void
    {
        $query->whereWithinDays('refunded_at', $startedOn, $endedOn);
    }

    /*
     * 1회 PT 결제: 총 횟수 1회인 PT 이용권의 결제. 지운 이용권의 결제도 들어간다.
     * 결제 내역 숫자 카드와 11 트레이너 관리 "1회 PT 매출" 이 같은 기준으로 쓴다 (정해야할것 10-B4, 11-C)
     */
    public function scopeWhereSinglePt(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('pt_ticket_id'), PtTicket::withTrashed()->select('id')->where('lesson_count', 1));
    }

    /*
     * 환불. 부르는 쪽이 트랜잭션 안에서 이 결제 행을 lockForUpdate 로 다시 읽고 PAID 인지, 금액이 결제 금액 이하인지 확인한 뒤 부른다.
     * PT 이용권 결제는 이용권을 끝내고 예정 수업을 취소한다. 완료 수업은 그대로 두어 트레이너 정산에 남는다 (정해야할것 10-B3).
     * 회원권 결제는 회원권을 끝낸다. 결제 금액(amount)은 바꾸지 않는다
     */
    public function refund(int $refundAmount): void
    {
        $refundedAt = now()->format('Y-m-d H:i:s');

        $this->update([
            'status' => PaymentStatus::REFUNDED,
            'refunded_at' => $refundedAt,
            'refund_amount' => $refundAmount,
            'refund_failed_at' => null,
            'refund_failure' => null,
        ]);

        if ($this->pt_ticket_id !== null) {
            // 07 예약 수락이 이용권 행을 잡고 수업을 만들므로 같은 행을 잡아 환불 뒤에 예정 수업이 새로 생기지 않게 한다
            $ptTicket = PtTicket::withTrashed()->lockForUpdate()->findOrFail($this->pt_ticket_id);
            $ptTicket->update(['refunded_at' => $refundedAt]);

            $lessons = Lesson::query()
                ->with(['centerUser.user', 'trainer'])
                ->where('pt_ticket_id', $ptTicket->id)
                ->where('status', LessonStatus::SCHEDULED)
                ->lockForUpdate()
                ->get();
            Lesson::query()->whereKey($lessons->modelKeys())->update(['status' => LessonStatus::CANCELED]);
            // 알림은 커밋 뒤에 나가서, 결제 취소가 실패해 롤백되면 보내지 않는다
            $lessons->each(fn (Lesson $lesson) => $lesson->notifyChanged(NotificationType::LESSON_CANCELED, '환불로 ' . $lesson->getScheduledLabel() . ' PT 수업이 취소됐어요'));
        }

        if ($this->membership_id !== null) {
            Membership::withTrashed()->whereKey($this->membership_id)->update(['refunded_at' => $refundedAt]);
        }

        if ($this->user_coupon_id !== null && $refundAmount === (int) $this->amount) {
            $userCoupon = UserCoupon::query()->lockForUpdate()->findOrFail($this->user_coupon_id);

            if ((int) $userCoupon->payment_id === (int) $this->id) {
                $userCoupon->markUnused();
            }
        }
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class)->withTrashed();
    }

    public function ptTicket()
    {
        return $this->belongsTo(PtTicket::class)->withTrashed();
    }

    public function ptBooking()
    {
        return $this->belongsTo(PtBooking::class);
    }

    public function userCoupon()
    {
        return $this->belongsTo(UserCoupon::class);
    }

    public function tossOrder()
    {
        return $this->belongsTo(PtBookingOrder::class, 'toss_order_id', 'order_id');
    }
}
