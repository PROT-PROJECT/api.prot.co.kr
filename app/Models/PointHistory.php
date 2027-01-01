<?php

namespace App\Models;

use App\Enums\PointReason;
use App\Traits\BelongsToCenterMember;
use App\Traits\FiltersByDays;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class PointHistory extends BaseModel
{
    use BelongsToCenterMember, FiltersByDays;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    const CHECK_IN_POINT = 100;

    const STREAK_BONUS_POINT = [2 => 200, 4 => 500];

    const STREAK_BONUS_REASONS = [2 => PointReason::STREAK_TWO_WEEKS, 4 => PointReason::STREAK_FOUR_WEEKS];

    const VALID_YEARS = 1;

    const EXPIRE_NOTICE_DAYS = 30;

    const ADJUST_MAX_POINT = 1000000;

    const MEMO_MAX_LENGTH = 100;

    const DISABLED_CENTER_MESSAGE = '포인트를 사용할 수 없는 매장입니다.';

    public function scopeWhereLot(Builder $query): void
    {
        $query->where('point', '>', 0);
    }

    public function scopeWhereUsable(Builder $query, Carbon $today): void
    {
        $query->where('point', '>', 0)
            ->where('remaining_point', '>', 0)
            ->where('expires_on', '>', $today->toDateString());
    }

    public function scopeWhereOwnedBy(Builder $query, int $userId, int $centerId): void
    {
        $query->where('user_id', $userId)->where('center_id', $centerId);
    }

    public function getReasonLabel(): string
    {
        return match ($this->reason) {
            PointReason::COUPON_EXCHANGE => $this->userCoupon ? "{$this->userCoupon->name} 교환" : PointReason::getLabel($this->reason),
            PointReason::COUPON_REFUND => $this->userCoupon ? "{$this->userCoupon->name} 회수 포인트 반환" : PointReason::getLabel($this->reason),
            PointReason::ADJUST => "직원 조정: {$this->memo}",
            default => PointReason::getLabel($this->reason),
        };
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function checkIn()
    {
        return $this->belongsTo(CheckIn::class);
    }

    public function userCoupon()
    {
        return $this->belongsTo(UserCoupon::class);
    }

    public function owner()
    {
        return $this->belongsTo(Owner::class)->withTrashed();
    }
}
