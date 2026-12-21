<?php

namespace App\Http\Resources;

use App\Enums\UserCouponStatus;
use App\Models\Center;
use App\Models\PointHistory;
use App\Models\UserCoupon;
use App\Services\PointWallet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PointSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $center = $this->resource['center'];
        $wallet = $this->resource['wallet'];

        $today = today();
        $balance = $wallet->getBalance($today);
        $expiring = $wallet->getExpiring(PointHistory::EXPIRE_NOTICE_DAYS, $today);
        $availableCouponCount = UserCoupon::query()
            ->where('user_id', $wallet->userId)
            ->where('center_id', $center->id)
            ->whereStatus(UserCouponStatus::AVAILABLE, $today)
            ->count();
        $isPointEnabled = $center->isPointEnabled();

        return [
            'is_point_enabled' => $isPointEnabled ? 1 : 0,
            'balance' => $balance,
            'expiring_point' => $expiring['point'],
            'expiring_on' => $expiring['expires_on'],
            'available_coupon_count' => $availableCouponCount,
            'is_menu_visible' => $isPointEnabled || $balance > 0 || $availableCouponCount > 0 ? 1 : 0,
            'disabled_message' => $isPointEnabled ? null : PointHistory::DISABLED_CENTER_MESSAGE,
        ];
    }
}
