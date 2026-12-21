<?php

namespace App\Console\Commands;

use App\Enums\NotificationType;
use App\Enums\UserCouponStatus;
use App\Models\UserCoupon;
use App\Services\Notifier;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class NotifyExpiringCoupons extends Command
{
    protected $signature = 'coupons:notify-expiring';

    protected $description = '3일 안에 만료되는 쿠폰이 있는 회원에게 만료 예정 알림을 보낸다';

    public function handle(): int
    {
        $today = today();

        $userCoupons = UserCoupon::query()
            ->with(['user', 'center'])
            ->whereHas('user', fn (Builder $userQuery) => $userQuery->withoutTrashed())
            ->whereHas('center', fn (Builder $centerQuery) => $centerQuery->withoutTrashed()->whereUsable())
            ->whereCenterMember()
            ->whereStatus(UserCouponStatus::AVAILABLE, $today)
            ->whereNull('expire_notified_at')
            ->where('valid_until', '<=', $today->copy()->addDays(UserCoupon::EXPIRE_NOTICE_DAYS)->toDateString())
            ->orderBy('id')
            ->get();

        $userCoupons->groupBy(fn (UserCoupon $userCoupon) => "{$userCoupon->user_id}-{$userCoupon->center_id}-{$userCoupon->valid_until}")
            ->each(fn (Collection $sameDayCoupons) => $this->notify($sameDayCoupons));

        return self::SUCCESS;
    }

    private function notify(Collection $sameDayCoupons): void
    {
        $firstCoupon = $sameDayCoupons->first();
        $otherCount = $sameDayCoupons->count() - 1;
        $couponName = "'{$firstCoupon->name}'" . ($otherCount > 0 ? " 외 {$otherCount}장" : ' 쿠폰');
        $validUntil = Carbon::parse($firstCoupon->valid_until)->format('n월 j일');

        DB::transaction(function () use ($sameDayCoupons, $firstCoupon, $couponName, $validUntil) {
            UserCoupon::query()->whereKey($sameDayCoupons->modelKeys())->update(['expire_notified_at' => now()->format('Y-m-d H:i:s')]);

            Notifier::send(
                [$firstCoupon->user],
                NotificationType::COUPON_EXPIRING,
                '곧 만료되는 쿠폰이 있어요',
                "{$firstCoupon->center->name} {$couponName}은 {$validUntil}까지 사용할 수 있어요.",
                $firstCoupon->center,
            );
        });
    }
}
