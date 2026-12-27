<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

// 회원이 가진 회원권. 이용중, 만료는 날짜로 계산한다
class Membership extends BaseModel
{
    use HasFactory, SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'pause_rule' => 'array',
    ];

    // 산 때의 휴회 조건을 남긴다. 상품에 아직 정한 적이 없으면 비워 두고 상품의 지금 조건을 따른다
    protected static function booted(): void
    {
        static::creating(function (Membership $membership) {
            $membership->pause_rule ??= MembershipProduct::withTrashed()->find($membership->membership_product_id)?->pause_rule;
        });
    }

    public function getPauseRule(): ?array
    {
        return $this->pause_rule ?? $this->membershipProduct?->pause_rule;
    }

    // 살아 있는 회원권: 환불하지 않았고 오늘이 started_on ~ ended_on 안. UserStatus, 체크인, 예약, 공지 노출 대상이 같이 쓴다
    public function scopeAlive(Builder $query): void
    {
        $today = today()->toDateString();

        $query->whereNull($query->qualifyColumn('refunded_at'))
            ->where($query->qualifyColumn('started_on'), '<=', $today)
            ->where($query->qualifyColumn('ended_on'), '>=', $today);
    }

    // 환불하지 않았고 이 날짜보다 늦게 끝난다. 시작 전 재등록분도 들어간다 (UserStatus 만료 임박)
    public function scopeEndsAfter(Builder $query, string $date): void
    {
        $query->whereNull($query->qualifyColumn('refunded_at'))
            ->where($query->qualifyColumn('ended_on'), '>', $date);
    }

    /*
     * 대표가 회원권을 새로 등록할 때의 시작일 (정해야할것 11-H). 환불하지 않았고 오늘 이후에 끝나는 회원권(살아 있는 것과 시작 전 재등록분)이 있으면
     * 그중 가장 늦은 종료일 다음 날, 없으면 오늘이다. 시작 전 재등록분도 보아 잇따라 등록해도 기간이 겹치지 않는다
     */
    public static function getNextStartedOn(int $centerUserId): Carbon
    {
        $lastEndedOn = static::query()
            ->where('center_user_id', $centerUserId)
            ->endsAfter(today()->subDay()->toDateString())
            ->max('ended_on');

        return $lastEndedOn === null ? today() : Carbon::parse($lastEndedOn)->addDay();
    }

    public function isActive(): int
    {
        $today = today();

        return $this->refunded_at === null
            && Carbon::parse($this->started_on)->lte($today)
            && Carbon::parse($this->ended_on)->gte($today) ? 1 : 0;
    }

    // 종료일 - 오늘 (일). 끝났으면 음수다
    public function getRemainingDays(): int
    {
        return (int) today()->diffInDays(Carbon::parse($this->ended_on), false);
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    public function membershipProduct()
    {
        return $this->belongsTo(MembershipProduct::class)->withTrashed();
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }
}
