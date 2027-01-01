<?php

namespace App\Models;

use App\Enums\CenterTrainerStatus;
use App\Enums\ConsentDocument;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;

// 트레이너의 센터 소속. 트레이너가 근무 센터에서 지우면 행을 지우고, 대표가 바꾸는 휴직, 퇴사는 상태로 남긴다
class CenterTrainer extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    /*
     * 트레이너 지금 센터 다시 정하기. 소속을 더하거나, 퇴사 처리하거나, 지우거나, 센터의 이용이 끝난 뒤에 부른다 (02, 11, 17).
     * 지금 센터의 소속이 남아 있고 퇴사가 아니고 센터가 지워지지 않았고 이용할 수 있으면 그대로 둔다. 아니면 남은 ACTIVE 소속 중 이용할 수 있고 가장 최근에 더한 센터로 바꾼다.
     * 이용할 수 있는 소속이 없으면 이용요금을 결제하지 않은 지금 센터를 그대로 두어, 대표가 다시 결제하면 원래 센터로 돌아오게 한다.
     * 지금 센터가 비어 있을 때 부르면 가장 최근에 더한 센터가 지금 센터가 되어 첫 근무 센터 추가도 이 함수로 처리된다. 소속이 하나도 없으면 비운다.
     * 부르는 쪽은 소속을 바꾸기 전에 트랜잭션 안에서 트레이너 계정 행을 lockForUpdate 로 잡고, 그때 다시 읽은 Trainer 를 넘긴다 (동시 요청이 서로의 결과를 덮지 않게)
     */
    public static function reassignCurrentCenter(Trainer $trainer): void
    {
        $currentCenterTrainer = $trainer->center_id === null ? null : static::query()
            ->whereWorking($trainer->center_id, $trainer->id)
            ->whereCenterNotDeleted()
            ->first();

        if ($currentCenterTrainer?->center->isUsable()) {
            return;
        }

        $activeQuery = fn () => static::query()
            ->where('trainer_id', $trainer->id)
            ->where('status', CenterTrainerStatus::ACTIVE)
            ->whereCenterNotDeleted()
            ->latest()
            ->latest('id');

        $nextCenterTrainer = $activeQuery()->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereUsable())->first()
            ?? $currentCenterTrainer
            ?? $activeQuery()->first();

        $trainer->update(['center_id' => $nextCenterTrainer?->center_id]);
    }

    /*
     * 이 센터에서 근무하는 트레이너들의 지금 센터를 다시 정한다. 이용요금 결제로 센터의 이용이 끝나거나 다시 열린 뒤에 부른다 (17).
     * 끝났으면 이 센터에 있던 트레이너를 이용할 수 있는 다른 소속 센터로 옮기고, 열렸으면 이용할 수 없는 센터에 머물던 트레이너를 옮긴다 (홈에서는 센터를 고를 수 없다)
     */
    public static function reassignCurrentCentersOf(int $centerId): void
    {
        static::query()
            ->where('center_id', $centerId)
            ->where('status', '!=', CenterTrainerStatus::RESIGNED)
            ->pluck('trainer_id')
            ->each(fn (int $trainerId) => DB::transaction(function () use ($trainerId) {
                $trainer = Trainer::query()->lockForUpdate()->find($trainerId);

                // 그사이 탈퇴한 계정은 그대로 둔다
                if ($trainer !== null) {
                    static::reassignCurrentCenter($trainer);
                }
            }));
    }

    // 이 트레이너의 이 센터 소속 가운데 퇴사(RESIGNED)하지 않은 것 (휴직 포함). 트레이너 지금 센터, 지금 센터 바꾸기, 담당 트레이너 고르기가 같이 쓴다
    public function scopeWhereWorking(Builder $query, int $centerId, int $trainerId): void
    {
        $query->where($query->qualifyColumn('center_id'), $centerId)
            ->where($query->qualifyColumn('trainer_id'), $trainerId)
            ->where($query->qualifyColumn('status'), '!=', CenterTrainerStatus::RESIGNED);
    }

    // 이 트레이너의 이 센터 소속 가운데 활동중(ACTIVE)인 것. 휴직, 퇴사는 빠진다 (07 예약할 수 있는 트레이너, 가능시간 등록)
    public function scopeWhereActive(Builder $query, int $centerId, int $trainerId): void
    {
        $query->where($query->qualifyColumn('center_id'), $centerId)
            ->where($query->qualifyColumn('trainer_id'), $trainerId)
            ->whereStatusActive();
    }

    // 활동중(ACTIVE) 소속. 예약할 수 있는 트레이너의 기준이라 isBookable(whereActive)과 신청의 bookableCenterTrainers 관계가 같이 쓴다
    public function scopeWhereStatusActive(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), CenterTrainerStatus::ACTIVE);
    }

    // 탈퇴하지 않았고 이용이 정지되지 않은 트레이너 계정의 소속
    public function scopeWhereTrainerUsable(Builder $query): void
    {
        $query->whereHas('trainer', fn (Builder $trainerQuery) => $trainerQuery->whereNull($trainerQuery->qualifyColumn('deleted_at'))->whereNotSuspended());
    }

    // 회원이 그 센터에서 예약할 수 있는 트레이너인지. 그 센터에 활동중으로 소속되고 이용이 정지되지 않은 트레이너 계정이다 (07, 11-K 와 같은 기준)
    public static function isBookable(int $centerId, Trainer $trainer): bool
    {
        return static::query()->whereActive($centerId, $trainer->id)->whereTrainerUsable()->exists();
    }

    // 센터가 지워지지 않은 소속. center 관계가 withTrashed 라 whereHas 만으로는 지운 센터가 걸러지지 않는다
    public function scopeWhereCenterNotDeleted(Builder $query): void
    {
        $query->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereNull($centerQuery->qualifyColumn('deleted_at')));
    }

    /*
     * 대표 트레이너 표 한 행의 계산값을 같이 읽는다 (11 계산 기준). 이번 달은 이번 달 1일 00:00:00 ~ 오늘 23:59:59 다.
     *   user_count: 이 센터 명부 행(지우지 않은 것)과 이은 이 트레이너의 연결 수 (트레이너앱 회원 목록 총 인원과 같다)
     *   joined_user_count, left_user_count: 이번 달에 생긴 이 센터 연결 수(명부 삭제 여부 상관없이), 이번 달에 명부 행이 지워진 연결 수 (증감 = 앞 - 뒤, 정해야할것 11-D)
     *   single_pt_amount, single_pt_count: 이 센터, 이 트레이너가 담당인 이번 달 1회 PT 결제의 금액 합과 건수. 환불 상관없이 센다 (정해야할것 11-C, 10-B4)
     */
    public function scopeWithBoardValues(Builder $query): void
    {
        $monthStartedAt = today()->startOfMonth()->format('Y-m-d H:i:s');
        $todayEndedAt = today()->endOfDay()->format('Y-m-d H:i:s');
        $sameCenterUser = fn (Builder $centerUserQuery) => $centerUserQuery->whereColumn($centerUserQuery->qualifyColumn('center_id'), $query->qualifyColumn('center_id'));
        $singlePtPayments = fn (Builder $paymentQuery) => $paymentQuery
            ->whereColumn($paymentQuery->qualifyColumn('center_id'), $query->qualifyColumn('center_id'))
            ->whereSinglePt()
            ->paidWithin(today()->startOfMonth()->toDateString(), today()->toDateString());

        $query->withCount([
            'trainerUsers as user_count' => fn (Builder $trainerUserQuery) => $trainerUserQuery->whereHas('centerUser', fn (Builder $centerUserQuery) => $sameCenterUser($centerUserQuery)
                ->whereNull($centerUserQuery->qualifyColumn('deleted_at'))),
            'trainerUsers as joined_user_count' => fn (Builder $trainerUserQuery) => $trainerUserQuery->whereHas('centerUser', $sameCenterUser)
                ->whereBetween($trainerUserQuery->qualifyColumn('created_at'), [$monthStartedAt, $todayEndedAt]),
            'trainerUsers as left_user_count' => fn (Builder $trainerUserQuery) => $trainerUserQuery->whereHas('centerUser', fn (Builder $centerUserQuery) => $sameCenterUser($centerUserQuery)
                ->whereBetween($centerUserQuery->qualifyColumn('deleted_at'), [$monthStartedAt, $todayEndedAt])),
            'payments as single_pt_count' => $singlePtPayments,
        ])->withSum(['payments as single_pt_amount' => $singlePtPayments], 'amount');
    }

    /*
     * 이 소속을 퇴사로 바꿀 수 없는 이유. 바꿀 수 있으면 null 이다 (대표, 관리자 퇴사 처리. 정해야할것 11-K, 07-12).
     * 퇴사한 센터는 트레이너가 지금 센터로 고를 수 없어 그 수업을 시작하거나 신청을 반려할 수 없다. 휴직은 신청을 수락, 반려할 수 있어 막지 않는다 (07-14)
     * 부르는 쪽이 트레이너 행을 잡고 이 소속을 다시 읽은 뒤에 부른다
     */
    public function getResignRejectedMessage(): ?string
    {
        if ($this->hasUnfinishedLesson()) {
            return '예정된 수업이 있어 퇴사로 바꿀 수 없습니다.';
        }

        if ($this->hasAwaitingBooking()) {
            return '대기 중인 예약 신청이 있어 퇴사로 바꿀 수 없습니다.';
        }

        return null;
    }

    const CONSENT_WITHDRAWN_MESSAGE = '트레이너가 개인정보 제공 동의를 철회한 소속이라 되돌릴 수 없습니다. 지점 대표가 트레이너 목록에서 삭제한 뒤 트레이너가 헬스장 코드로 다시 등록해야 합니다.';

    // 이 지점 개인정보 제공 동의의 가장 최근 기록이 철회됐는지. 퇴사를 되돌리면 동의 없이 다시 제공하게 돼 대표와 본사의 되돌리기를 막는다
    public function hasWithdrawnConsent(): bool
    {
        $latest = ConsentRecord::query()
            ->where('account_type', (new Trainer())->getMorphClass())
            ->where('account_id', $this->trainer_id)
            ->where('document', ConsentDocument::CENTER_THIRD_PARTY)
            ->where('center_id', $this->center_id)
            ->latest('id')
            ->first();

        return $latest !== null && $latest->withdrawn_at !== null;
    }

    // 이 센터에서 이 트레이너의 끝나지 않은 수업(예정, 진행 중)이 있다. 트레이너 근무 센터 삭제(02, 정해야할것 02-F)와 대표 퇴사 처리, 소속 삭제(11)를 막는다
    public function hasUnfinishedLesson(): bool
    {
        return Lesson::query()
            ->where('center_id', $this->center_id)
            ->where('trainer_id', $this->trainer_id)
            ->unfinished()
            ->exists();
    }

    /*
     * 이 센터에서 이 트레이너가 받은 응답을 기다리는 예약 신청이 있다. 트레이너 근무 센터 삭제(정해야할것 07-11)와 대표 퇴사 처리, 소속 삭제(07-12)를 막는다.
     * 소속이 빠지거나 퇴사하면 트레이너가 그 센터를 지금 센터로 고를 수 없어 신청을 보거나 반려할 수 없다. 예약 시각이 지난 대기 신청은 응답 대기에 나오지 않아 막지 않는다
     */
    public function hasAwaitingBooking(): bool
    {
        return PtBooking::query()
            ->where('center_id', $this->center_id)
            ->where('trainer_id', $this->trainer_id)
            ->whereAwaiting()
            ->exists();
    }

    /*
     * 이 센터에서 이 트레이너가 담당인 이용권 가운데 끝나지 않은 것(시작 전 포함)이 있다. 대표 소속 삭제를 막는다 (정해야할것 11-L).
     * 대표가 명부에서 지운 회원의 이용권은 뺀다. 그 회원은 회원 표에 없어 담당을 바꿀 수 없어, 넣으면 만료까지 트레이너를 지울 수 없다.
     * 이용권의 명부 관계가 withTrashed 라 명부 행의 deleted_at 으로 거른다
     */
    public function hasUnfinishedTicket(): bool
    {
        return PtTicket::query()
            ->where('center_id', $this->center_id)
            ->where('trainer_id', $this->trainer_id)
            ->endsAfter(today()->subDay()->toDateString())
            ->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->whereNull($centerUserQuery->qualifyColumn('deleted_at')))
            ->exists();
    }

    // 근속 연차 (대표 트레이너 표 "3년차"): 입사일부터 오늘까지 꽉 찬 해 수 + 1. 24.11.02 입사면 2026.11.19 에 3년차다
    public function getTenureYears(): int
    {
        return max(0, (int) Carbon::parse($this->joined_on)->diffInYears(today(), false)) + 1;
    }

    // 이번 달 담당 회원 증감 (대표 트레이너 표 "+2", "-1"). withBoardValues 로 읽은 값을 쓴다
    public function getUserChangeCount(): int
    {
        return (int) $this->joined_user_count - (int) $this->left_user_count;
    }

    // 이 트레이너의 회원 연결 (11 담당 회원 수). 센터는 부르는 쪽이 명부 행으로 거른다
    public function trainerUsers()
    {
        return $this->hasMany(TrainerUser::class, 'trainer_id', 'trainer_id');
    }

    // 이 트레이너가 담당인 결제 (11 1회 PT 매출). 센터는 부르는 쪽이 거른다
    public function payments()
    {
        return $this->hasMany(Payment::class, 'trainer_id', 'trainer_id');
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }
}
