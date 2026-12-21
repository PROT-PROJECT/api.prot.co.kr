<?php

namespace App\Models;

use App\Enums\CouponTarget;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class Coupon extends BaseModel
{
    use HasFactory, SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    const NAME_MAX_LENGTH = 50;

    const MAX_POINT = 1000000;

    const MAX_AMOUNT = 10000000;

    const MAX_VALID_DAYS = 365;

    const MAX_MONTHLY_LIMIT = 100;

    const NOT_EXCHANGEABLE_MESSAGE = '지금은 교환할 수 없는 쿠폰이에요.';

    const NO_PT_PRODUCT_LABEL = '사용 가능한 상품 없음';

    const EXCHANGE_STATE_AVAILABLE = 'available';

    const EXCHANGE_STATE_SHORTAGE = 'shortage';

    const EXCHANGE_STATE_UNAVAILABLE = 'unavailable';

    public static function getShortageMessage(int $shortagePoint): string
    {
        return number_format($shortagePoint) . ' P가 모자라요.';
    }

    public static function getMonthlyLimitMessage(int $monthlyLimit): string
    {
        return "이번 달에는 더 교환할 수 없어요. (한 달 {$monthlyLimit}장)";
    }

    public function scopeWhereExchangeable(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_visible'), 1)
            ->where(fn (Builder $query) => $query->where($query->qualifyColumn('target'), '!=', CouponTarget::PRODUCT)->orWhereHas('ptProducts'));
    }

    public function isExchangeable(): bool
    {
        return (int) $this->is_visible === 1 && ($this->target !== CouponTarget::PRODUCT || $this->ptProducts->isNotEmpty());
    }

    public function countIssuedInMonth(int $userId, Carbon $now): int
    {
        return $this->userCoupons()->where('user_id', $userId)->whereIssuedInMonth($now)->count();
    }

    public function isMonthlyLimitReached(int $issuedThisMonthCount): bool
    {
        return $this->monthly_limit !== null && $issuedThisMonthCount >= (int) $this->monthly_limit;
    }

    public function getExchangeRejectedMessage(bool $isPointEnabled, int $issuedThisMonthCount, int $balance): ?string
    {
        $shortagePoint = (int) $this->required_point - $balance;

        return match (true) {
            !$isPointEnabled => PointHistory::DISABLED_CENTER_MESSAGE,
            $this->isMonthlyLimitReached($issuedThisMonthCount) => static::getMonthlyLimitMessage((int) $this->monthly_limit),
            $shortagePoint > 0 => static::getShortageMessage($shortagePoint),
            default => null,
        };
    }

    public static function describeTarget(string $target, array $ptProductNames): string
    {
        if ($target !== CouponTarget::PRODUCT) {
            return CouponTarget::getLabel($target);
        }

        return count($ptProductNames) === 0 ? self::NO_PT_PRODUCT_LABEL : implode(', ', $ptProductNames);
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function ptProducts()
    {
        return $this->belongsToMany(PtProduct::class, 'coupon_pt_products');
    }

    public function userCoupons()
    {
        return $this->hasMany(UserCoupon::class);
    }
}
