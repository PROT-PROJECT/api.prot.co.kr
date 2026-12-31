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

class Payment extends BaseModel
{
    use FiltersByDays, HasFactory;

    const INSTALLMENT_MONTHS = [0, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];

    const CARD_ONLY_INSTALLMENT_MESSAGE = '할부는 카드 결제만 고를 수 있습니다.';

    const BOOKING_REJECTED_REFUND_REASON = 'PT 예약 신청 반려';

    const BOOKING_EXPIRED_REFUND_REASON = 'PT 예약 신청 승인 마감';

    const BOOKING_CANCELED_REFUND_REASON = 'PT 예약 신청 취소';

    const BOOKING_NOT_SAVED_REFUND_REASON = 'PT 예약 신청 실패';

    const OWNER_REFUND_REASON = '헬스장 환불';

    const ALREADY_REFUNDED_MESSAGE = '이미 환불한 결제입니다.';

    const NOT_TOSS_PAYMENT_RECEIPT_MESSAGE = '회원앱에서 결제한 결제만 영수증을 출력할 수 있습니다.';

    const RECEIPT_NOT_FOUND_MESSAGE = '토스페이먼츠에 발급된 영수증이 없습니다.';

    const PENDING_BOOKING_REFUND_MESSAGE = '아직 수락하지 않은 예약 신청의 결제입니다. 트레이너가 반려하거나 회원이 신청을 취소하면 전액 환불됩니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function getInstallmentRejectedMessage(?string $method, int $installmentMonths): ?string
    {
        return $installmentMonths > 0 && $method !== PaymentMethod::CARD ? self::CARD_ONLY_INSTALLMENT_MESSAGE : null;
    }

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

    public static function linkPtTicket(PtBooking $ptBooking, PtTicket $ptTicket): void
    {
        static::query()
            ->where('pt_booking_id', $ptBooking->id)
            ->where('status', PaymentStatus::PAID)
            ->update(['pt_ticket_id' => $ptTicket->id]);
    }

    public function isTossPayment(): bool
    {
        return $this->toss_payment_key !== null;
    }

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

    public function getRefundTaxAmount(): ?int
    {
        if ($this->refund_amount === null) {
            return null;
        }

        return MathUtils::getTaxAmount($this->amount) - MathUtils::getTaxAmount($this->amount - $this->refund_amount);
    }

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

    public function refundWithToss(int $refundAmount, string $cancelReason): void
    {
        $this->refund($refundAmount);

        if ($this->isTossPayment()) {
            TossPayments::cancel($this->tossOrder->getTossSecretKey(), $this->toss_payment_key, $cancelReason, $refundAmount);
        }
    }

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

    public function scopeRefundedWithin(Builder $query, ?string $startedOn, ?string $endedOn): void
    {
        $query->whereWithinDays('refunded_at', $startedOn, $endedOn);
    }

    public function scopeWhereSinglePt(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('pt_ticket_id'), PtTicket::withTrashed()->select('id')->where('lesson_count', 1));
    }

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
