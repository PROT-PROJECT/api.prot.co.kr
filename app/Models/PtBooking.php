<?php

namespace App\Models;

use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Enums\PtCancelPolicy;
use App\Services\Notifier;
use App\Traits\FiltersByDays;
use App\Traits\HasScheduledTime;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class PtBooking extends BaseModel
{
    use FiltersByDays, HasFactory, HasScheduledTime;

    const RESCHEDULE_HOURS = 24;

    // 회원 신청과 트레이너 승인은 수업 시작 이만큼 전에 마감한다
    const APPROVAL_DEADLINE_MINUTES = 30;

    const APPROVAL_DEADLINE_PASSED_MESSAGE = '승인 마감(수업 30분 전)이 지나 수락할 수 없습니다.';

    const NOT_BOOKABLE_TRAINER_MESSAGE = '이 헬스장에서 예약할 수 없는 트레이너입니다.';

    const NOT_FREE_TIME_MESSAGE = '예약할 수 없는 시간입니다. 다른 시간을 골라 주세요.';

    const USER_SCHEDULE_OVERLAPPED_MESSAGE = '같은 시간에 신청한 예약이 있습니다.';

    const NOT_BOOKABLE_PRODUCT_MESSAGE = '예약할 수 없는 상품입니다.';

    const NO_REMAINING_MESSAGE = '남은 횟수가 없습니다.';

    const OUT_OF_TICKET_PERIOD_MESSAGE = '이용권 기간 밖의 날짜입니다.';

    const TRIAL_ONCE_MESSAGE = '무료 체험은 한 번만 신청할 수 있습니다.';

    const NOT_MY_BOOKING_MESSAGE = '내 예약 신청만 처리할 수 있습니다.';

    const ALREADY_RESPONDED_MESSAGE = '이미 응답한 신청입니다.';

    const RESCHEDULE_NOT_ALLOWED_MESSAGE = '트레이너가 확정된 수업의 시간 변경을 받지 않습니다.';

    const CANCEL_DEADLINE_PASSED_MESSAGE = '취소 마감이 지나 취소할 수 없습니다.';

    const RESCHEDULE_DEADLINE_PASSED_MESSAGE = '취소 마감이 지나 예약을 바꿀 수 없습니다.';

    const CANCEL_POLICY_CHANGED_MESSAGE = '헬스장의 취소 기준이 바뀌었습니다. 바뀐 기준을 확인한 뒤 다시 신청해주세요.';

    const PAYMENT_REQUIRED_MESSAGE = '결제가 필요한 상품입니다. 결제 후 신청해주세요.';

    protected $guarded = ['id'];

    protected $casts = [
        'purposes' => 'array',
        'product_snapshot' => 'array',
    ];

    /*
     * 상품을 고른 신청의 신청 때 상품 값 (수락할 때 만들 이용권, 기간 확인). 결제한 신청은 결제 주문, 결제 없는 신청은 신청에 남긴 값이고,
     * 남긴 값이 없는 예전 신청은 지금 상품이다. 돌려주는 모델은 저장하지 않는다
     */
    public function getProductAtRequest(): PtProduct
    {
        $order = PtBookingOrder::query()->where('pt_booking_id', $this->id)->first();

        if ($order) {
            return $order->toPtProductSnapshot();
        }

        $product = PtProduct::withTrashed()->findOrFail($this->pt_product_id);

        return $this->product_snapshot === null
            ? $product
            : $product->forceFill([...$this->product_snapshot, 'name' => $this->product_name, 'lesson_minutes' => $this->lesson_minutes]);
    }

    public function getRound(): int
    {
        if ($this->status === PtBookingStatus::ACCEPTED || $this->isCanceledAfterAccepted()) {
            return $this->lesson->round;
        }

        if ($this->pt_ticket_id === null) {
            return 1;
        }

        return $this->ptTicket->getUsedCount() + 1;
    }

    public function isCanceledAfterAccepted(): bool
    {
        return $this->status === PtBookingStatus::CANCELED && $this->responded_at !== null;
    }

    public function isOwnedBy(User $user): bool
    {
        return CenterUser::withTrashed()
            ->whereKey($this->center_user_id)
            ->where('user_id', $user->id)
            ->exists();
    }

    public function getCancelRejectedMessage(): ?string
    {
        if ($this->status === PtBookingStatus::PENDING) {
            return null;
        }

        if ($this->status !== PtBookingStatus::ACCEPTED) {
            return '대기 중이거나 승인된 신청만 취소할 수 있습니다.';
        }

        if ($this->lesson->status !== LessonStatus::SCHEDULED || $this->lesson->hasScheduledStartPassed()) {
            return '시작 전인 수업만 취소할 수 있습니다.';
        }

        if ($this->isCancelDeadlinePassed()) {
            return self::CANCEL_DEADLINE_PASSED_MESSAGE;
        }

        return null;
    }

    public function isCancelPenalized(): bool
    {
        return $this->cancel_policy === null
            && $this->status === PtBookingStatus::ACCEPTED
            && $this->getCancelRejectedMessage() === null
            && $this->lesson->isLateCancelNow();
    }

    public function getCancelCutoff(): ?Carbon
    {
        if ($this->cancel_policy === null) {
            return null;
        }

        return PtCancelPolicy::getCutoff($this->cancel_policy, $this->cancel_hours, $this->getCancelBaseStartedAt());
    }

    public function getCancelDeadline(): ?Carbon
    {
        if ($this->cancel_policy === null) {
            return null;
        }

        return PtCancelPolicy::getDeadline($this->cancel_policy, $this->cancel_hours, $this->getCancelBaseStartedAt());
    }

    private function getCancelBaseStartedAt(): Carbon
    {
        return Carbon::parse($this->status === PtBookingStatus::ACCEPTED ? $this->lesson->scheduled_started_at : $this->scheduled_started_at);
    }

    public function isCancelDeadlinePassed(): bool
    {
        $cancelCutoff = $this->getCancelCutoff();

        return $cancelCutoff !== null && now()->gte($cancelCutoff);
    }

    public function getRescheduleRejectedMessage(): ?string
    {
        if (!in_array($this->status, [PtBookingStatus::PENDING, PtBookingStatus::ACCEPTED], true)) {
            return '대기 중이거나 승인된 신청만 바꿀 수 있습니다.';
        }

        $hasStarted = $this->status === PtBookingStatus::ACCEPTED
            ? $this->lesson->status !== LessonStatus::SCHEDULED || $this->lesson->hasScheduledStartPassed()
            : $this->hasScheduledStartPassed();

        if ($hasStarted) {
            return '시작 전인 예약만 바꿀 수 있습니다.';
        }

        if (!$this->centerSubscription->isUsable()) {
            return Center::UNUSABLE_MESSAGE;
        }

        if ($this->isRescheduleBlockedByTrainer()) {
            return self::RESCHEDULE_NOT_ALLOWED_MESSAGE;
        }

        if ($this->rescheduled_at !== null) {
            return '예약 변경은 한 번만 할 수 있습니다.';
        }

        if (now()->gt(Carbon::parse($this->created_at)->addHours(self::RESCHEDULE_HOURS))) {
            return '예약 후 24시간이 지나 바꿀 수 없습니다.';
        }

        if ($this->status === PtBookingStatus::ACCEPTED && $this->cancel_policy === null && $this->lesson->isLateCancelNow()) {
            return '수업 시작 24시간 이내에는 예약을 바꿀 수 없습니다.';
        }

        if ($this->status === PtBookingStatus::ACCEPTED && $this->isCancelDeadlinePassed()) {
            return self::RESCHEDULE_DEADLINE_PASSED_MESSAGE;
        }

        if ($this->centerUser->trashed()) {
            return '헬스장 회원 목록에서 삭제되어 예약을 바꿀 수 없습니다.';
        }

        $ticketMessage = $this->ptTicket?->getUnusableMessage();

        if ($ticketMessage) {
            return $ticketMessage;
        }

        if (!$this->isTrainerBookable()) {
            return self::NOT_BOOKABLE_TRAINER_MESSAGE;
        }

        return null;
    }

    public function isRescheduleBlockedByTrainer(): bool
    {
        return $this->status === PtBookingStatus::ACCEPTED && !$this->trainer->trainerProfile->allows_booking_reschedule;
    }

    public function isTrainerBookable(): bool
    {
        return $this->bookableCenterTrainers->contains('center_id', $this->center_id);
    }

    public static function isApprovalDeadlinePassed(string $startedAt): bool
    {
        return Carbon::parse($startedAt)->subMinutes(self::APPROVAL_DEADLINE_MINUTES)->lte(now());
    }

    // $isExpired: 트레이너가 승인 마감까지 답하지 않아 자동으로 끝내는 신청이다
    public function reject(bool $isExpired = false): PtBooking|string
    {
        $ptBooking = static::query()->lockForUpdate()->findOrFail($this->id);

        if ($ptBooking->status !== PtBookingStatus::PENDING) {
            return self::ALREADY_RESPONDED_MESSAGE;
        }

        // 잠금을 기다리는 사이 회원이 시간을 뒤로 옮겼으면 끝내지 않는다
        if ($isExpired && !self::isApprovalDeadlinePassed($ptBooking->scheduled_started_at)) {
            return self::ALREADY_RESPONDED_MESSAGE;
        }

        $ptBooking->update([
            'status' => PtBookingStatus::REJECTED,
            'responded_at' => now()->format('Y-m-d H:i:s'),
            'expired_at' => $isExpired ? now()->format('Y-m-d H:i:s') : null,
        ]);

        Notifier::send([$ptBooking->centerUser->user], NotificationType::PT_BOOKING_REJECTED, "{$ptBooking->trainer->name} 트레이너", $isExpired ? '승인 마감이 지나 PT 예약 신청이 종료됐어요' : 'PT 예약이 반려됐어요', $ptBooking);

        if ($isExpired) {
            Notifier::send([$ptBooking->trainer], NotificationType::PT_BOOKING_CANCELED, "{$ptBooking->centerUser->name} 회원", '승인 마감이 지나 PT 예약 신청이 종료됐어요', $ptBooking);
        }

        Payment::refundForBooking($ptBooking, $isExpired ? Payment::BOOKING_EXPIRED_REFUND_REASON : Payment::BOOKING_REJECTED_REFUND_REASON);

        return $ptBooking;
    }

    public function scopeWhereAwaiting(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), PtBookingStatus::PENDING)->whereStartNotPassed();
    }

    public static function hasUserScheduleOverlapping(int $centerUserId, string $startedAt, string $endedAt, ?PtBooking $movingBooking = null): bool
    {
        $hasPendingBooking = static::query()
            ->where('center_user_id', $centerUserId)
            ->where('status', PtBookingStatus::PENDING)
            ->overlapping($startedAt, $endedAt)
            ->exceptMoving($movingBooking)
            ->exists();

        return $hasPendingBooking || Lesson::query()
            ->where('center_user_id', $centerUserId)
            ->where('status', '!=', LessonStatus::CANCELED)
            ->overlapping($startedAt, $endedAt)
            ->exceptMoving($movingBooking)
            ->exists();
    }

    public function scopeExceptMoving(Builder $query, ?PtBooking $movingBooking): void
    {
        if ($movingBooking) {
            $query->whereKeyNot($movingBooking->id);
        }
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerSubscription()
    {
        return $this->hasOne(CenterSubscription::class, 'center_id', 'center_id');
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function ptProduct()
    {
        return $this->belongsTo(PtProduct::class)->withTrashed();
    }

    public function ptTicket()
    {
        return $this->belongsTo(PtTicket::class)->withTrashed();
    }

    // 신청 때 앱에서 한 결제. 결제 없는 신청은 null 이다
    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function lesson()
    {
        return $this->hasOne(Lesson::class);
    }

    public function bookableCenterTrainers()
    {
        return $this->hasMany(CenterTrainer::class, 'trainer_id', 'trainer_id')
            ->whereStatusActive()
            ->whereTrainerUsable();
    }
}
