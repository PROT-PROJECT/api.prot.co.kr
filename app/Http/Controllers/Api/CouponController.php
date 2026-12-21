<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\CouponRequest;
use App\Http\Resources\CouponResource;
use App\Http\Resources\UserCouponResource;
use App\Models\Coupon;
use App\Models\UserCoupon;
use App\Services\PointWallet;
use Illuminate\Database\Eloquent\Builder;

class CouponController extends ApiController
{
    public function index()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $center = $centerUser->center;
        $now = now();
        $balance = (new PointWallet($centerUser->user_id, $center->id))->getBalance($now);

        $coupons = Coupon::query()
            ->with('ptProducts')
            ->withCount(['userCoupons as issued_this_month_count' => fn (Builder $query) => $query->where('user_id', $centerUser->user_id)->whereIssuedInMonth($now)])
            ->where('center_id', $center->id)
            ->whereExchangeable()
            ->orderBy('required_point')
            ->orderBy('id')
            ->get();

        return $this->success([
            'balance' => $balance,
            'is_point_enabled' => $center->isPointEnabled() ? 1 : 0,
            'coupons' => $coupons->map(fn (Coupon $coupon) => CouponResource::make($coupon)->forMember($balance, $center->isPointEnabled())),
        ]);
    }

    public function exchange(CouponRequest $request, Coupon $coupon)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        if ((int) $coupon->center_id !== (int) $centerUser->center_id) {
            return $this->failed(Coupon::NOT_EXCHANGEABLE_MESSAGE);
        }

        $result = UserCoupon::exchange($centerUser->user, $coupon, $request->exchange_key);

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success([
            'user_coupon' => UserCouponResource::make($result),
            'balance' => (new PointWallet($centerUser->user_id, $centerUser->center_id))->getBalance(),
        ]);
    }
}
