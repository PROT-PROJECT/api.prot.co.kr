<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\PtProductRequest;
use App\Http\Resources\PtProductResource;
use App\Models\PtProduct;

class PtProductController extends ApiController
{
    const NOT_MY_PRODUCT_MESSAGE = '자기 상품만 고칠 수 있습니다.';

    public function index()
    {
        $center = $this->getCurrentCenterOrFail();

        $products = PtProduct::query()
            ->where('center_id', $center->id)
            ->where('trainer_id', auth()->id())
            ->ordered()
            ->get();

        return PtProductResource::collection($products);
    }

    public function store(PtProductRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $product = PtProduct::query()->create([
            'center_id' => $center->id,
            'trainer_id' => auth()->id(),
            'type' => PtProduct::getTypeByPrice((int) $request->price),
            'name' => $request->name,
            'subtitle' => $request->subtitle,
            'lesson_count' => $request->lesson_count,
            'lesson_minutes' => $request->lesson_minutes,
            'price' => $request->price,
            'valid_months' => $request->valid_months,
        ]);

        return $this->success(PtProductResource::make($product->refresh()));
    }

    public function update(PtProductRequest $request, PtProduct $ptProduct)
    {
        if (!$this->isMyProduct($ptProduct)) {
            return $this->failed(self::NOT_MY_PRODUCT_MESSAGE);
        }

        $ptProduct->update([
            'type' => PtProduct::getTypeByPrice((int) $request->price),
            'name' => $request->name,
            'subtitle' => $request->subtitle,
            'lesson_count' => $request->lesson_count,
            'lesson_minutes' => $request->lesson_minutes,
            'price' => $request->price,
            'valid_months' => $request->valid_months,
        ]);

        return $this->success(PtProductResource::make($ptProduct->refresh()));
    }

    public function visibility(PtProductRequest $request, PtProduct $ptProduct)
    {
        if (!$this->isMyProduct($ptProduct)) {
            return $this->failed(self::NOT_MY_PRODUCT_MESSAGE);
        }

        $ptProduct->update(['is_visible' => $request->boolean('is_visible') ? 1 : 0]);

        return $this->success(PtProductResource::make($ptProduct->refresh()));
    }

    public function destroy(PtProduct $ptProduct)
    {
        if (!$this->isMyProduct($ptProduct)) {
            return $this->failed(self::NOT_MY_PRODUCT_MESSAGE);
        }

        $ptProduct->delete();

        return $this->success();
    }

    private function isMyProduct(PtProduct $ptProduct): bool
    {
        return $ptProduct->trainer_id === auth()->id() && $ptProduct->center_id === $this->getCurrentCenterOrFail()->id;
    }
}
