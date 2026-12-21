<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\CouponTarget;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\CouponRequest;
use App\Http\Resources\CouponResource;
use App\Models\Coupon;
use App\Models\PtProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CouponController extends ApiController
{
    public function index(CouponRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $coupons = Coupon::query()
            ->with('ptProducts')
            ->withCount([
                'userCoupons as issued_count',
                'userCoupons as used_count' => fn (Builder $query) => $query->whereNotNull('used_at'),
            ])
            ->where('center_id', $center->id)
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return CouponResource::collection($coupons);
    }

    public function store(CouponRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $ptProductIds = $this->getPtProductIds($request);

        if ($ptProductIds === null) {
            return $this->failed('지금 헬스장의 PT 상품만 고를 수 있습니다.');
        }

        $coupon = DB::transaction(function () use ($request, $center, $ptProductIds) {
            $coupon = Coupon::query()->create(['center_id' => $center->id, ...$this->getCouponInput($request)]);
            $coupon->ptProducts()->sync($ptProductIds);

            return $coupon;
        });

        return $this->success(CouponResource::make($coupon->load('ptProducts')));
    }

    public function update(CouponRequest $request, Coupon $coupon)
    {
        $center = $this->getCurrentCenterOrFail();

        if ((int) $coupon->center_id !== (int) $center->id) {
            return $this->failed('자기 헬스장 쿠폰만 수정할 수 있습니다.');
        }

        $ptProductIds = $this->getPtProductIds($request);

        if ($ptProductIds === null) {
            return $this->failed('지금 헬스장의 PT 상품만 고를 수 있습니다.');
        }

        DB::transaction(function () use ($request, $coupon, $ptProductIds) {
            $coupon->update($this->getCouponInput($request));
            $coupon->ptProducts()->sync($ptProductIds);
        });

        return $this->success(CouponResource::make($coupon->refresh()->load('ptProducts')));
    }

    public function updateVisibility(CouponRequest $request, Coupon $coupon)
    {
        $center = $this->getCurrentCenterOrFail();

        if ((int) $coupon->center_id !== (int) $center->id) {
            return $this->failed('자기 헬스장 쿠폰만 수정할 수 있습니다.');
        }

        $coupon->update(['is_visible' => $request->integer('is_visible')]);

        return $this->success(CouponResource::make($coupon->load('ptProducts')));
    }

    public function destroy(Coupon $coupon)
    {
        $center = $this->getCurrentCenterOrFail();

        if ((int) $coupon->center_id !== (int) $center->id) {
            return $this->failed('자기 헬스장 쿠폰만 삭제할 수 있습니다.');
        }

        $coupon->delete();

        return $this->success();
    }

    private function getCouponInput(CouponRequest $request): array
    {
        return [
            'name' => $request->name,
            'required_point' => $request->integer('required_point'),
            'discount_amount' => $request->integer('discount_amount'),
            'target' => $request->target,
            'min_payment_amount' => $request->integer('min_payment_amount'),
            'valid_days' => $request->integer('valid_days'),
            'monthly_limit' => $request->filled('monthly_limit') ? $request->integer('monthly_limit') : null,
            'is_visible' => $request->integer('is_visible'),
        ];
    }

    private function getPtProductIds(CouponRequest $request): ?array
    {
        if ($request->target !== CouponTarget::PRODUCT) {
            return [];
        }

        $ptProductIds = collect($request->pt_product_ids)->map(fn ($id) => (int) $id)->unique()->values();
        $centerProductCount = PtProduct::query()
            ->where('center_id', $this->getCurrentCenterOrFail()->id)
            ->whereIn('id', $ptProductIds)
            ->count();

        return $centerProductCount === $ptProductIds->count() ? $ptProductIds->all() : null;
    }
}
