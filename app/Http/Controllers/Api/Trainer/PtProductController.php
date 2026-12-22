<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\PtProductRequest;
use App\Http\Resources\PtProductResource;
use App\Models\PtProduct;

/*
 * 트레이너 PT 상품관리 (상품 카드, 노출 스위치, 상품등록과 상품수정 모달).
 * 상품을 고치거나 지워도 이미 만든 PT 이용권, 결제는 산 때의 이름, 가격, 횟수를 그대로 가진다
 */
class PtProductController extends ApiController
{
    const NOT_MY_PRODUCT_MESSAGE = '자기 상품만 고칠 수 있습니다.';

    /** 지금 센터의 내 상품 전체. 화면에 페이지가 없어 모두 내려주고, 숨긴 상품도 스위치를 다시 켤 수 있게 내려준다
     */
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

    /** 상품 등록. 노출은 컬럼 기본값(1), 순서는 AutoOrder 라 목록 맨 아래에 온다
     */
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

        // 컬럼 기본값(is_visible)과 글자로 온 숫자가 응답에 그대로 나가지 않게 저장한 값을 다시 읽는다
        return $this->success(PtProductResource::make($product->refresh()));
    }

    // 노출과 순서는 바꾸지 않는다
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

    /** 노출 스위치. 숨긴 상품은 회원앱 예약 상품 목록(07)에서만 빠진다
     */
    public function visibility(PtProductRequest $request, PtProduct $ptProduct)
    {
        if (!$this->isMyProduct($ptProduct)) {
            return $this->failed(self::NOT_MY_PRODUCT_MESSAGE);
        }

        $ptProduct->update(['is_visible' => $request->boolean('is_visible') ? 1 : 0]);

        return $this->success(PtProductResource::make($ptProduct->refresh()));
    }

    /** 상품 삭제 (soft delete). 만든 이용권이 있어도 막지 않는다 (이용권이 산 때의 값을 가지고 상품 관계는 withTrashed 다)
     */
    public function destroy(PtProduct $ptProduct)
    {
        if (!$this->isMyProduct($ptProduct)) {
            return $this->failed(self::NOT_MY_PRODUCT_MESSAGE);
        }

        $ptProduct->delete();

        return $this->success();
    }

    // 같은 트레이너의 상품이어도 지금 센터가 아닌 센터 상품은 고칠 수 없다
    private function isMyProduct(PtProduct $ptProduct): bool
    {
        return $ptProduct->trainer_id === auth()->id() && $ptProduct->center_id === $this->getCurrentCenterOrFail()->id;
    }
}
