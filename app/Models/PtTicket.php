<?php

namespace App\Models;

use App\Enums\LessonStatus;
use App\Enums\PtBookingStatus;
use App\Enums\PtProductType;
use App\Enums\TrainerUserSource;
use App\Traits\FiltersByDays;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

// 회원이 가진 PT 이용권
class PtTicket extends BaseModel
{
    use FiltersByDays, HasFactory, SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'cancel_change' => 'array',
        'pause_rule' => 'array',
    ];

    /*
     * 상품을 고른 예약 신청을 수락해 만드는 이용권 (07 수락, 시더). 이름, 종류, 횟수, 1회 시간, 가격은 상품 값이고 시작일은 수락한 날,
     * 만료일은 getExpiredOn 이 정한다 (시작일이 1일 차).
     * 담당 트레이너 연결이 없으면 PT 이용권 경로(TICKET)로 잇는다. 트레이너 본인 동작이라 담당 회원 등록 알림은 보내지 않는다 (15)
     */
    public static function createForBooking(PtBooking $ptBooking, PtProduct $ptProduct, Carbon $acceptedAt): static
    {
        $startedOn = $acceptedAt->copy()->startOfDay();

        $ptTicket = static::query()->create([
            'center_id' => $ptBooking->center_id,
            'center_user_id' => $ptBooking->center_user_id,
            'trainer_id' => $ptBooking->trainer_id,
            'pt_product_id' => $ptProduct->id,
            'name' => $ptProduct->name,
            'type' => $ptProduct->type,
            'lesson_count' => $ptProduct->lesson_count,
            'lesson_minutes' => $ptProduct->lesson_minutes,
            'price' => $ptProduct->price,
            // 신청 때 값이 있으면 그 휴회 규정이다. 없으면 creating 이 지금 상품에서 읽는다
            'pause_rule' => $ptProduct->pause_rule,
            // 결제와 함께 신청한 상품은 신청할 때 동의한 규정이다
            'cancel_policy' => $ptBooking->cancel_policy,
            'cancel_hours' => $ptBooking->cancel_hours,
            'started_on' => $startedOn->toDateString(),
            'expired_on' => static::getExpiredOn($startedOn, $ptProduct->valid_days, (int) $ptProduct->valid_months),
        ]);

        TrainerUser::query()->firstOrCreate(
            ['trainer_id' => $ptBooking->trainer_id, 'center_user_id' => $ptBooking->center_user_id],
            ['source' => TrainerUserSource::TICKET, 'created_at' => $acceptedAt, 'updated_at' => $acceptedAt],
        );

        MembershipPause::stopNewTicket($ptTicket);

        return $ptTicket;
    }

    // 기간 없는 PT 는 이 만료일로 저장한다. 만료 비교가 그대로 통한다
    const NO_END = '9999-12-31';

    // 시작일이 1일 차다. validDays 가 null 이면 개월 상품, 0 이면 기간 없음
    public static function getExpiredOn(Carbon $startedOn, ?int $validDays, int $validMonths): string
    {
        if ($validDays === 0) {
            return self::NO_END;
        }

        $end = $validDays === null ? $startedOn->copy()->addMonthsNoOverflow($validMonths) : $startedOn->copy()->addDays($validDays);

        return $end->subDay()->toDateString();
    }

    protected static function booted(): void
    {
        static::creating(function (PtTicket $ptTicket) {
            $ptTicket->pause_rule ??= PtProduct::withTrashed()->find($ptTicket->pt_product_id)?->pause_rule;

            $rule = Center::withTrashed()->find($ptTicket->center_id)?->getCancelRule();

            if ($rule === null) {
                return;
            }

            if ($ptTicket->cancel_policy === null) {
                $ptTicket->cancel_policy = $rule['booking_cancel_policy'];
                $ptTicket->cancel_hours = $rule['booking_cancel_hours'];
            }

            $ptTicket->is_restorable ??= $rule['is_booking_restorable'];
        });
    }

    public function getPauseRule(): ?array
    {
        return $this->pause_rule ?? $this->ptProduct?->pause_rule;
    }

    // 회원이 동의했고 적용일이 된 변경
    public function getAppliedCancelChange(): ?array
    {
        $change = $this->cancel_change;

        return ($change['is_agreed'] ?? 0) === 1 && $change['effective_on'] <= today()->toDateString() ? $change : null;
    }

    public function isRestorableNow(): bool
    {
        return (bool) ($this->getAppliedCancelChange()['is_restorable'] ?? $this->is_restorable);
    }

    // 이 이용권으로 예약할 때 적용하는 규정 [정책, 시간]
    public function getCancelPolicy(Center $center): array
    {
        $change = $this->getAppliedCancelChange();
        if ($change !== null) {
            return [$change['cancel_policy'], $change['cancel_hours']];
        }

        if ($this->cancel_policy !== null) {
            return [$this->cancel_policy, $this->cancel_hours];
        }

        $rule = $center->getCancelRule();

        return [$rule['booking_cancel_policy'], $rule['booking_cancel_hours']];
    }

    // 살아 있는 PT 이용권: 환불하지 않았고 오늘이 started_on ~ expired_on 안이고 남은 횟수가 1 이상. UserStatus, 체크인, 예약, 공지 노출 대상이 같이 쓴다
    public function scopeAlive(Builder $query): void
    {
        $today = today()->toDateString();

        $query->whereNull($query->qualifyColumn('refunded_at'))
            ->where($query->qualifyColumn('started_on'), '<=', $today)
            ->where($query->qualifyColumn('expired_on'), '>=', $today)
            ->hasRemaining();
    }

    // 환불하지 않았고 남은 횟수가 있고 이 날짜보다 늦게 끝난다. 시작 전 재등록분도 들어간다 (UserStatus 만료 임박)
    public function scopeEndsAfter(Builder $query, string $date): void
    {
        $query->whereNull($query->qualifyColumn('refunded_at'))
            ->where($query->qualifyColumn('expired_on'), '>', $date)
            ->hasRemaining();
    }

    // 끝난 PT 이용권: 환불했거나, 만료일이 지났거나, 횟수를 다 썼다 (11 재등록률). 시작 전인 이용권은 끝난 것이 아니다
    public function scopeEnded(Builder $query): void
    {
        $query->where(fn (Builder $endedQuery) => $endedQuery
            ->whereNotNull($endedQuery->qualifyColumn('refunded_at'))
            ->orWhere($endedQuery->qualifyColumn('expired_on'), '<', today()->toDateString())
            ->orWhereNot(fn (Builder $remainingQuery) => $remainingQuery->hasRemaining()));
    }

    // 계약이 살아 있다: 환불하지 않았고 만료 전이며, 남은 횟수가 있거나 아직 끝나지 않은 수업이 있다 (건강정보 열람 조건)
    public function scopeInContract(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('refunded_at'))
            ->where($query->qualifyColumn('expired_on'), '>=', today()->toDateString())
            ->where(fn (Builder $openQuery) => $openQuery
                ->where(fn (Builder $remainingQuery) => $remainingQuery->hasRemaining())
                ->orWhereIn($openQuery->qualifyColumn('id'), Lesson::query()->whereIn('status', [LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS])->whereNotNull('pt_ticket_id')->select('pt_ticket_id')));
    }

    // 남은 횟수가 1 이상이다 (횟수를 쓴 수업 수 < 총 횟수. 횟수를 쓴 수업은 CANCELED 가 아닌 수업과 늦은 취소 수업, Lesson::scopeUsesTicket)
    public function scopeHasRemaining(Builder $query): void
    {
        $usedCount = Lesson::query()
            ->selectRaw('count(*)')
            ->whereColumn('lessons.pt_ticket_id', $query->qualifyColumn('id'))
            ->usesTicket();

        $query->where($usedCount, '<', DB::raw($query->qualifyColumn('lesson_count')));
    }

    /*
     * 센터에서 그 날짜 범위(시작일 00:00:00 ~ 끝일 23:59:59) 안에 만든 PT 이용권 수 (03 대시보드 KPI PT 등록 건수).
     * 예약 수락(07)과 대표 등록(11)으로 생긴 이용권을 모두 세고 무료 체험도 센다. 지운 이용권은 빠진다
     */
    public static function countCreatedWithin(int $centerId, string $startedOn, string $endedOn): int
    {
        return static::query()
            ->where('center_id', $centerId)
            ->whereWithinDays('created_at', $startedOn, $endedOn)
            ->count();
    }

    // 목록에서 이용권마다 수업 수를 세지 않게 used_count 를 같이 읽는다 (getUsedCount 와 같은 기준)
    public function scopeWithUsedCount(Builder $query): void
    {
        $query->withCount([
            'lessons as used_count' => fn (Builder $lessonQuery) => $lessonQuery->usesTicket(),
            'lessons as deducted_count' => fn (Builder $lessonQuery) => $lessonQuery->deducted(),
        ]);
    }

    // 회원(명부 행)이 그 트레이너 예약에 쓸 수 있는 이용권: 환불하지 않은 이용권 (07 예약 옵션, 시간 칸, 신청. 환불한 이용권은 쓰지 않는다, 정해야할것 10-B3)
    public function scopeUsableFor(Builder $query, int $centerUserId, int $trainerId): void
    {
        $query->where($query->qualifyColumn('center_user_id'), $centerUserId)
            ->where($query->qualifyColumn('trainer_id'), $trainerId)
            ->whereNull($query->qualifyColumn('refunded_at'));
    }

    // 목록에서 이용권마다 대기 신청 수를 세지 않게 pending_booking_count 를 같이 읽는다 (07 예약 옵션)
    public function scopeWithPendingBookingCount(Builder $query): void
    {
        $query->withCount(['ptBookings as pending_booking_count' => fn ($ptBookingQuery) => $ptBookingQuery->where('status', PtBookingStatus::PENDING)]);
    }

    /*
     * 새로 신청할 수 있는 남은 횟수. 남은 횟수에서 이 이용권을 쓰는 대기 신청 수를 뺀다 (07 예약 옵션, 신청).
     * 대기 신청이 모두 수락되면 남은 횟수를 넘지 않게 신청 때 막는다
     */
    public function getBookableCount(): int
    {
        $pendingBookingCount = $this->pending_booking_count ?? $this->ptBookings()->where('status', PtBookingStatus::PENDING)->count();

        return $this->getRemainingCount() - $pendingBookingCount;
    }

    /*
     * 회원이 제때 취소해 돌려준 이용권: 지웠고, 회원이 취소한 상품 신청(pt_product_id 가 있고 수락 때 이 이용권이 채워졌다)이 있고, 횟수를 쓴 수업이 없다.
     * 승인 뒤 제때 취소가 상품 신청 수락으로 만든 무료 체험 이용권을 이 모양으로 지운다 (returnIfUnusedTrial). 무료 체험 사용 판정은 이 이용권을 세지 않는다 (정해야할것 07-17).
     * 관리자가 지운 이용권은 들지 않는다: 관리자가 취소한 수업의 신청은 ACCEPTED 로 남고, 대표가 등록한 체험권으로 한 신청은 상품 신청이 아니다
     */
    public function scopeWhereReturned(Builder $query): void
    {
        $query->whereNotNull($query->qualifyColumn('deleted_at'))
            ->whereHas('ptBookings', fn (Builder $ptBookingQuery) => $ptBookingQuery
                ->where($ptBookingQuery->qualifyColumn('status'), PtBookingStatus::CANCELED)
                ->whereNotNull($ptBookingQuery->qualifyColumn('pt_product_id')))
            ->whereDoesntHave('lessons', fn (Builder $lessonQuery) => $lessonQuery->usesTicket());
    }

    /*
     * 이 이용권의 신청을 이어 갈 수 없는 이유. 이어 갈 수 있으면 null 이다 (트레이너 수락, 회원 예약 변경과 그 시간 칸이 같이 쓴다).
     * 신청 뒤에 대표가 환불했거나 지운 이용권이다 (정해야할것 10-B3)
     */
    public function getUnusableMessage(): ?string
    {
        if ($this->refunded_at !== null) {
            return '환불한 이용권입니다.';
        }

        if ($this->trashed()) {
            return PtBooking::NOT_BOOKABLE_PRODUCT_MESSAGE;
        }

        return null;
    }

    /*
     * 이 이용권으로 이 시각의 수업을 잡을 수 없는 이유. 잡을 수 있으면 null 이다 (트레이너 예약 수락, 관리자 수업 수정).
     * 환불했거나 지운 이용권, 남은 횟수가 없는 이용권, 이용권 기간 밖의 날짜다.
     * $checksPeriod 가 false 면 기간을 보지 않는다 (관리자가 완료로 되살리는 수업). $checksRemaining 이 false 면 남은 횟수를 보지 않는다 (이미 횟수를 쓴 늦은 취소, 완료 수업을 관리자가 예정으로 되돌릴 때)
     * 부르는 쪽이 이 이용권 행을 잡은 뒤에 부른다
     */
    public function getLessonRejectedMessage(string $scheduledStartedAt, bool $checksPeriod = true, bool $checksRemaining = true): ?string
    {
        $unusableMessage = $this->getUnusableMessage();

        if ($unusableMessage) {
            return $unusableMessage;
        }

        if ($checksRemaining && $this->getRemainingCount() < 1) {
            return PtBooking::NO_REMAINING_MESSAGE;
        }

        if ($checksPeriod && $this->isPausedOn(Carbon::parse($scheduledStartedAt)->toDateString())) {
            return MembershipPause::PAUSED_MESSAGE;
        }

        if ($checksPeriod && !$this->coversDate(Carbon::parse($scheduledStartedAt)->toDateString())) {
            return PtBooking::OUT_OF_TICKET_PERIOD_MESSAGE;
        }

        return null;
    }

    /*
     * 횟수를 쓴 수업 하나가 횟수를 돌려받은 뒤(회원의 제때 취소, 관리자 취소, 관리자가 늦은 취소 표시를 지움) 그 회차보다 큰, 횟수를 쓴 수업의 회차를 1씩 줄인다 (완료 수업 포함).
     * 다음 수업 회차가 횟수를 쓴 수업 수 + 1 이라 줄이지 않으면 다음에 수락한 수업과 회차가 겹친다. 횟수를 돌려받은 수업과 다른 취소 수업의 회차는 그대로 둔다.
     * 부르는 쪽이 이 이용권 행을 잡고(수락이 회차를 매길 때 잡는 행) 그 수업을 바꾼 뒤에 부른다
     */
    public function decrementRoundsAfter(int $round): void
    {
        $this->lessons()->usesTicket()->where('round', '>', $round)->decrement('round');
    }

    /*
     * 회원이 취소한 상품 신청이 수락으로 만든 무료 체험 이용권을 지운다 (회원의 제때 취소, 관리자가 그 수업의 늦은 취소 표시를 지운 때). 그 이용권에 횟수를 쓴 수업이나 대기 신청이 남아 있으면 그대로 둔다.
     * 지운 이용권은 예약 옵션 다회권 보유, 지금 PT 이용권에서 빠지고, 무료 체험 사용 판정(CenterUser::hasTrialTicket)이 세지 않아 무료 체험을 다시 신청할 수 있다.
     * 부르는 쪽이 이 이용권 행을 잡고 수업을 취소한 뒤에 부른다
     */
    public function returnIfUnusedTrial(): void
    {
        if ($this->type !== PtProductType::TRIAL || $this->trashed()) {
            return;
        }

        $isUsed = $this->lessons()->usesTicket()->exists()
            || $this->ptBookings()->where('status', PtBookingStatus::PENDING)->exists();

        if (!$isUsed) {
            $this->delete();
        }
    }

    // 이 날짜가 이용권 기간(started_on ~ expired_on) 안이다
    public function coversDate(string $date): bool
    {
        return $this->started_on <= $date && $date <= $this->expired_on && !$this->isPausedOn($date);
    }

    public function isPausedOn(string $date): bool
    {
        return $this->pauses->contains(fn (MembershipPause $pause) => $pause->started_on <= $date && $date <= $pause->ended_on);
    }

    public function pauses()
    {
        return $this->hasMany(MembershipPause::class, 'center_user_id', 'center_user_id')->where('status', MembershipPause::APPROVED);
    }

    // 이 이용권의 수업 중 횟수를 쓴 수 (예정, 진행 중, 완료와 늦은 취소. 정해야할것 07-17). 다음 수업 회차는 이 값 + 1 이다
    public function getUsedCount(): int
    {
        return $this->used_count ?? $this->lessons()->usesTicket()->count();
    }

    // 진행 횟수를 이미 구했으면 넘겨서 수업 수를 다시 세지 않게 한다
    // 화면에 사용한 횟수로 보여 주는 수. 예약 가능 횟수는 getUsedCount 를 쓴다
    public function getDeductedCount(): int
    {
        return $this->deducted_count ?? $this->lessons()->deducted()->count();
    }

    public function getRemainingCount(?int $usedCount = null): int
    {
        return $this->lesson_count - ($usedCount ?? $this->getUsedCount());
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    public function ptProduct()
    {
        return $this->belongsTo(PtProduct::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function lessons()
    {
        return $this->hasMany(Lesson::class);
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    // 이 이용권을 쓰는 예약 신청 (07)
    public function ptBookings()
    {
        return $this->hasMany(PtBooking::class);
    }
}
