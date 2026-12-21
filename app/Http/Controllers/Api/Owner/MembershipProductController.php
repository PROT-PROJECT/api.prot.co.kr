<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\MembershipProductRequest;
use App\Http\Resources\MembershipProductResource;
use App\Models\MembershipProduct;

class MembershipProductController extends ApiController
{
    const NOT_CURRENT_CENTER_UPDATE_MESSAGE = '지금 센터의 상품만 수정할 수 있습니다.';

    public function index()
    {
        $center = $this->getCurrentCenterOrFail();

        $products = MembershipProduct::query()
            ->where('center_id', $center->id)
            ->ordered()
            ->get();

        return MembershipProductResource::collection($products);
    }

    public function store(MembershipProductRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $product = MembershipProduct::query()->create([
            'center_id' => $center->id,
            'name' => $request->name,
            'months' => $request->months,
            'price' => $request->price,
        ]);

        return $this->success(MembershipProductResource::make($product->refresh()));
    }

    public function update(MembershipProductRequest $request, MembershipProduct $membershipProduct)
    {
        if (!$this->isCurrentCenterProduct($membershipProduct)) {
            return $this->failed(self::NOT_CURRENT_CENTER_UPDATE_MESSAGE);
        }

        $membershipProduct->update([
            'name' => $request->name,
            'months' => $request->months,
            'price' => $request->price,
        ]);

        return $this->success(MembershipProductResource::make($membershipProduct->refresh()));
    }

    public function visibility(MembershipProductRequest $request, MembershipProduct $membershipProduct)
    {
        if (!$this->isCurrentCenterProduct($membershipProduct)) {
            return $this->failed(self::NOT_CURRENT_CENTER_UPDATE_MESSAGE);
        }

        $membershipProduct->update(['is_visible' => $request->boolean('is_visible') ? 1 : 0]);

        return $this->success(MembershipProductResource::make($membershipProduct->refresh()));
    }

    public function destroy(MembershipProduct $membershipProduct)
    {
        if (!$this->isCurrentCenterProduct($membershipProduct)) {
            return $this->failed('지금 센터의 상품만 삭제할 수 있습니다.');
        }

        $membershipProduct->delete();

        return $this->success();
    }

    private function isCurrentCenterProduct(MembershipProduct $membershipProduct): bool
    {
        return $membershipProduct->center_id === $this->getCurrentCenterOrFail()->id;
    }
}
