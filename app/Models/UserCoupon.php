<?php

namespace App\Models;

use App\Enums\NotificationType;
use App\Services\Notifier;
use App\Enums\CouponTarget;
use App\Enums\PointReason;
use App\Enums\UserCouponStatus;
use App\Services\PointWallet;
use App\Traits\BelongsToCenterMember;
use App\Traits\FiltersByDays;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class UserCoupon extends BaseModel
{
    use BelongsToCenterMember, FiltersByDays;

    protected $guarded = ['id'];

    protected $casts = [
        'pt_products' => 'array',
    ];

    const EXPIRE_NOTICE_DAYS = 3;

    const REVOKE_REASON_MAX_LENGTH = 100;

    const EXCHANGE_KEY_MAX_LENGTH = 64;

    const TAB_AVAILABLE = 'available';

    const TAB_USED = 'used';

    const TAB_EXPIRED = 'expired';

    const TABS = [self::TAB_AVAILABLE, self::TAB_USED, self::TAB_EXPIRED];

    const UNUSABLE_MESSAGES = [
        UserCouponStatus::USED => '이미 사용한 쿠폰이에요.',
        UserCouponStatus::EXPIRED => '유효기간이 지난 쿠폰이에요.',
        UserCouponStatus::REVOKED => '센터에서 회수한 쿠폰이에요.',
    ];

    public function getStatus(?Carbon $now = null): string
    {
        $now ??= now();

        if ($this->revoked_at !== null) {
            return UserCouponStatus::REVOKED;
        }

        if ($this->used_at !== null) {
            return UserCouponStatus::USED;
        }

        return Carbon::parse($this->valid_until)->toDateString() < $now->toDateString() ? UserCouponStatus::EXPIRED : UserCouponStatus::AVAILABLE;
    }

    public function isAvailable(?Carbon $now = null): bool
    {
        return $this->getStatus($now) === UserCouponStatus::AVAILABLE;
    }

    public function scopeWithCenterUserName(Builder $query): void
    {
        $query->addSelect(['center_user_name' => CenterUser::withTrashed()
            ->select('center_users.name')
            ->whereColumn('center_users.center_id', 'user_coupons.center_id')
            ->whereColumn('center_users.user_id', 'user_coupons.user_id')
            ->orderByDesc('center_users.id')
            ->limit(1)]);
    }

    public function scopeWhereStatus(Builder $query, string $status, Carbon $today): void
    {
        $validUntil = $query->qualifyColumn('valid_until');

        match ($status) {
            UserCouponStatus::REVOKED => $query->whereNotNull($query->qualifyColumn('revoked_at')),
            UserCouponStatus::USED => $query->whereNull($query->qualifyColumn('revoked_at'))->whereNotNull($query->qualifyColumn('used_at')),
            UserCouponStatus::EXPIRED => $query->whereNull($query->qualifyColumn('revoked_at'))->whereNull($query->qualifyColumn('used_at'))->where($validUntil, '<', $today->toDateString()),
            UserCouponStatus::AVAILABLE => $query->whereNull($query->qualifyColumn('revoked_at'))->whereNull($query->qualifyColumn('used_at'))->where($validUntil, '>=', $today->toDateString()),
        };
    }

    public function scopeWhereIssuedInMonth(Builder $query, Carbon $now): void
    {
        $query->whereWithinDays('issued_at', $now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString());
    }

    public function scopeWhereTab(Builder $query, string $tab, Carbon $today): void
    {
        match ($tab) {
            self::TAB_AVAILABLE => $query->whereStatus(UserCouponStatus::AVAILABLE, $today),
            self::TAB_USED => $query->whereStatus(UserCouponStatus::USED, $today),
            self::TAB_EXPIRED => $query->where(fn (Builder $query) => $query
                ->whereStatus(UserCouponStatus::EXPIRED, $today)
                ->orWhere(fn (Builder $query) => $query->whereStatus(UserCouponStatus::REVOKED, $today))),
        };
    }

    public function getRejectedMessageFor(PtProduct $ptProduct, ?Carbon $now = null): ?string
    {
        $status = $this->getStatus($now);

        if ($status !== UserCouponStatus::AVAILABLE) {
            return self::UNUSABLE_MESSAGES[$status];
        }

        if ((int) $this->center_id !== (int) $ptProduct->center_id) {
            return '이 센터에서 사용할 수 없는 쿠폰이에요.';
        }

        if ($this->target === CouponTarget::PRODUCT && !in_array((int) $ptProduct->id, $this->getPtProductIds(), true)) {
            return '이 상품에는 사용할 수 없는 쿠폰이에요.';
        }

        if ((int) $ptProduct->price < (int) $this->min_payment_amount) {
            return number_format($this->min_payment_amount) . '원 이상 결제할 때 사용할 수 있어요.';
        }

        if ((int) $ptProduct->price <= (int) $this->discount_amount) {
            return '할인 금액이 결제 금액 이상이라 사용할 수 없어요.';
        }

        return null;
    }

    public function getPtProductIds(): array
    {
        return collect($this->pt_products ?? [])->map(fn (array $ptProduct) => (int) $ptProduct['id'])->all();
    }

    public function getTargetLabel(): string
    {
        return Coupon::describeTarget($this->target, collect($this->pt_products ?? [])->pluck('name')->all());
    }

    public static function getValidUntil(Carbon $issuedAt, int $validDays): string
    {
        return $issuedAt->copy()->addDays($validDays - 1)->toDateString();
    }

    public static function exchange(User $user, Coupon $coupon, string $exchangeKey): static|string
    {
        return DB::transaction(function () use ($user, $coupon, $exchangeKey) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $exchanged = static::query()->where('user_id', $user->id)->where('exchange_key', $exchangeKey)->first();

            if ($exchanged) {
                return (int) $exchanged->coupon_id === (int) $coupon->id ? $exchanged : '요청을 처리할 수 없어요. 화면을 다시 열어주세요.';
            }

            $coupon = Coupon::query()->with(['center', 'ptProducts'])->find($coupon->id);

            if (!$coupon || !$coupon->isExchangeable()) {
                return Coupon::NOT_EXCHANGEABLE_MESSAGE;
            }

            $now = now();
            $wallet = new PointWallet($user->id, $coupon->center_id);
            $rejectedMessage = $coupon->getExchangeRejectedMessage($coupon->center->isPointEnabled(), $coupon->countIssuedInMonth($user->id, $now), $wallet->getBalance($now));

            if ($rejectedMessage !== null) {
                return $rejectedMessage;
            }

            $userCoupon = static::query()->create([
                'user_id' => $user->id,
                'center_id' => $coupon->center_id,
                'coupon_id' => $coupon->id,
                'exchange_key' => $exchangeKey,
                'name' => $coupon->name,
                'required_point' => $coupon->required_point,
                'discount_amount' => $coupon->discount_amount,
                'target' => $coupon->target,
                'pt_products' => $coupon->target === CouponTarget::PRODUCT
                    ? $coupon->ptProducts->map(fn (PtProduct $ptProduct) => ['id' => $ptProduct->id, 'name' => $ptProduct->name])->values()->all()
                    : null,
                'min_payment_amount' => $coupon->min_payment_amount,
                'valid_until' => static::getValidUntil($now, (int) $coupon->valid_days),
                'issued_at' => $now->format('Y-m-d H:i:s'),
            ]);

            $wallet->spend(PointReason::COUPON_EXCHANGE, (int) $coupon->required_point, ['user_coupon_id' => $userCoupon->id]);

            return $userCoupon;
        });
    }

    public static function revoke(int $userCouponId, Owner $owner, string $reason): static|string
    {
        return DB::transaction(function () use ($userCouponId, $owner, $reason) {
            $userCoupon = static::query()->lockForUpdate()->findOrFail($userCouponId);

            if (!$userCoupon->isAvailable()) {
                return '사용 가능한 쿠폰만 회수할 수 있습니다.';
            }

            $userCoupon->update([
                'revoked_at' => now()->format('Y-m-d H:i:s'),
                'revoke_reason' => $reason,
                'revoked_owner_id' => $owner->id,
            ]);

            // 교환에 실제로 쓴 만큼 돌려준다. 유효기간은 새로 1년. 두 번 돌려주지 않는 것은 위의 잠금과 isAvailable 이 막는다
            $spentPoint = -(int) PointHistory::query()->where('user_coupon_id', $userCoupon->id)->where('reason', PointReason::COUPON_EXCHANGE)->sum('point');

            if ($spentPoint > 0) {
                (new PointWallet((int) $userCoupon->user_id, (int) $userCoupon->center_id))
                    ->earn(PointReason::COUPON_REFUND, $spentPoint, ['user_coupon_id' => $userCoupon->id, 'owner_id' => $owner->id]);
            }

            return $userCoupon;
        });
    }

    public function markUsed(Payment $payment): void
    {
        $this->update(['used_at' => now()->format('Y-m-d H:i:s'), 'payment_id' => $payment->id]);

        Notifier::sendToOwner($this->center, NotificationType::OWNER_COUPON_USED, "{$this->name} 쿠폰을 사용했습니다.", $this->user->name);
    }

    public function markUnused(): void
    {
        $this->update(['used_at' => null, 'payment_id' => null]);
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function coupon()
    {
        return $this->belongsTo(Coupon::class)->withTrashed();
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function revokedOwner()
    {
        return $this->belongsTo(Owner::class, 'revoked_owner_id')->withTrashed();
    }
}
