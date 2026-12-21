<?php

namespace App\Models;

use App\Enums\CenterTrainerStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;

class CenterTrainer extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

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

    public static function reassignCurrentCentersOf(int $centerId): void
    {
        static::query()
            ->where('center_id', $centerId)
            ->where('status', '!=', CenterTrainerStatus::RESIGNED)
            ->pluck('trainer_id')
            ->each(fn (int $trainerId) => DB::transaction(function () use ($trainerId) {
                $trainer = Trainer::query()->lockForUpdate()->find($trainerId);

                if ($trainer !== null) {
                    static::reassignCurrentCenter($trainer);
                }
            }));
    }

    public function scopeWhereWorking(Builder $query, int $centerId, int $trainerId): void
    {
        $query->where($query->qualifyColumn('center_id'), $centerId)
            ->where($query->qualifyColumn('trainer_id'), $trainerId)
            ->where($query->qualifyColumn('status'), '!=', CenterTrainerStatus::RESIGNED);
    }

    public function scopeWhereActive(Builder $query, int $centerId, int $trainerId): void
    {
        $query->where($query->qualifyColumn('center_id'), $centerId)
            ->where($query->qualifyColumn('trainer_id'), $trainerId)
            ->whereStatusActive();
    }

    public function scopeWhereStatusActive(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), CenterTrainerStatus::ACTIVE);
    }

    public function scopeWhereTrainerUsable(Builder $query): void
    {
        $query->whereHas('trainer', fn (Builder $trainerQuery) => $trainerQuery->whereNull($trainerQuery->qualifyColumn('deleted_at'))->whereNotSuspended());
    }

    public static function isBookable(int $centerId, Trainer $trainer): bool
    {
        return static::query()->whereActive($centerId, $trainer->id)->whereTrainerUsable()->exists();
    }

    public function scopeWhereCenterNotDeleted(Builder $query): void
    {
        $query->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereNull($centerQuery->qualifyColumn('deleted_at')));
    }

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

    public function hasUnfinishedLesson(): bool
    {
        return Lesson::query()
            ->where('center_id', $this->center_id)
            ->where('trainer_id', $this->trainer_id)
            ->unfinished()
            ->exists();
    }

    public function hasAwaitingBooking(): bool
    {
        return PtBooking::query()
            ->where('center_id', $this->center_id)
            ->where('trainer_id', $this->trainer_id)
            ->whereAwaiting()
            ->exists();
    }

    public function hasUnfinishedTicket(): bool
    {
        return PtTicket::query()
            ->where('center_id', $this->center_id)
            ->where('trainer_id', $this->trainer_id)
            ->endsAfter(today()->subDay()->toDateString())
            ->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->whereNull($centerUserQuery->qualifyColumn('deleted_at')))
            ->exists();
    }

    public function getTenureYears(): int
    {
        return max(0, (int) Carbon::parse($this->joined_on)->diffInYears(today(), false)) + 1;
    }

    public function getUserChangeCount(): int
    {
        return (int) $this->joined_user_count - (int) $this->left_user_count;
    }

    public function trainerUsers()
    {
        return $this->hasMany(TrainerUser::class, 'trainer_id', 'trainer_id');
    }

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
