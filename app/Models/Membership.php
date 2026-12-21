<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class Membership extends BaseModel
{
    use HasFactory, SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function scopeAlive(Builder $query): void
    {
        $today = today()->toDateString();

        $query->whereNull($query->qualifyColumn('refunded_at'))
            ->where($query->qualifyColumn('started_on'), '<=', $today)
            ->where($query->qualifyColumn('ended_on'), '>=', $today);
    }

    public function scopeEndsAfter(Builder $query, string $date): void
    {
        $query->whereNull($query->qualifyColumn('refunded_at'))
            ->where($query->qualifyColumn('ended_on'), '>', $date);
    }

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
