<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserCouponStatus;
use App\Http\Requests\UserCouponRequest;
use App\Http\Resources\UserCouponResource;
use App\Models\PtProduct;
use App\Models\UserCoupon;

class UserCouponController extends ApiController
{
    public function index(UserCouponRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $userCoupons = UserCoupon::query()
            ->where('user_id', $centerUser->user_id)
            ->where('center_id', $centerUser->center_id)
            ->whereTab($request->tab, today())
            ->latest('issued_at')
            ->latest('id')
            ->paginate($request->per_page ?? 20);

        return UserCouponResource::collection($userCoupons);
    }

    public function forPayment(UserCouponRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $ptProduct = PtProduct::query()->where('center_id', $centerUser->center_id)->find($request->integer('pt_product_id'));

        if (!$ptProduct) {
            return $this->failed('결제할 상품을 찾을 수 없습니다.');
        }

        $userCoupons = UserCoupon::query()
            ->where('user_id', $centerUser->user_id)
            ->where('center_id', $ptProduct->center_id)
            ->whereStatus(UserCouponStatus::AVAILABLE, today())
            ->get()
            ->sortBy([
                fn (UserCoupon $a, UserCoupon $b) => ($a->getRejectedMessageFor($ptProduct) !== null) <=> ($b->getRejectedMessageFor($ptProduct) !== null),
                fn (UserCoupon $a, UserCoupon $b) => (int) $b->discount_amount <=> (int) $a->discount_amount,
                fn (UserCoupon $a, UserCoupon $b) => [$a->valid_until, $a->id] <=> [$b->valid_until, $b->id],
            ])
            ->values();

        $recommended = $userCoupons->first(fn (UserCoupon $userCoupon) => $userCoupon->getRejectedMessageFor($ptProduct) === null);

        return $this->success($userCoupons->map(fn (UserCoupon $userCoupon) => UserCouponResource::make($userCoupon)
            ->forPtProduct($ptProduct, $recommended !== null && $recommended->is($userCoupon))));
    }
}
