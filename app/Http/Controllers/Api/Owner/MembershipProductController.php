<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\PauseRuleRequest;
use App\Http\Requests\Owner\MembershipProductRequest;
use App\Http\Resources\MembershipProductResource;
use App\Models\MembershipProduct;

/*
 * 대표 설정 헬스장 상품의 정기 회원권 카드와 회원권 추가, 수정 모달.
 * 상품을 고치거나 지워도 이미 등록한 회원권(Membership)은 산 때의 이름, 기간, 가격을 그대로 가진다
 */
class MembershipProductController extends ApiController
{
    const NOT_CURRENT_CENTER_UPDATE_MESSAGE = '지금 센터의 상품만 수정할 수 있습니다.';

    /** 지금 센터 회원권 상품 전체. 카드에 페이지가 없어 모두 내려주고, 숨긴 상품도 스위치를 다시 켤 수 있게 내려준다
     */
    public function index()
    {
        $center = $this->getCurrentCenterOrFail();

        $products = MembershipProduct::query()
            ->where('center_id', $center->id)
            ->ordered()
            ->get();

        return MembershipProductResource::collection($products);
    }

    /** 회원권 상품 추가. 노출은 컬럼 기본값(1), 순서는 AutoOrder 라 카드 맨 아래에 온다
     */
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

        // 요청에서 글자로 온 숫자("3")가 응답에 그대로 나가지 않게 저장한 값을 다시 읽는다 (추가, 목록 응답과 같은 모양)
        return $this->success(MembershipProductResource::make($membershipProduct->refresh()));
    }

    /** 노출 스위치. 회원앱 센터 자세히보기와 대표 센터 미리보기의 이용권 안내에만 영향을 준다 (정해야할것 04-B)
     */
    public function visibility(MembershipProductRequest $request, MembershipProduct $membershipProduct)
    {
        if (!$this->isCurrentCenterProduct($membershipProduct)) {
            return $this->failed(self::NOT_CURRENT_CENTER_UPDATE_MESSAGE);
        }

        $membershipProduct->update(['is_visible' => $request->boolean('is_visible') ? 1 : 0]);

        return $this->success(MembershipProductResource::make($membershipProduct->refresh()));
    }

    /** 회원권 상품 삭제 (soft delete). 판매된 회원권이 있어도 막지 않는다 (회원권이 산 때의 값을 가지고 상품 관계는 withTrashed 다)
     */
    public function destroy(MembershipProduct $membershipProduct)
    {
        if (!$this->isCurrentCenterProduct($membershipProduct)) {
            return $this->failed('지금 센터의 상품만 삭제할 수 있습니다.');
        }

        $membershipProduct->delete();

        return $this->success();
    }

    // 대표의 다른 지점 상품도 지금 센터가 아니면 고칠 수 없다
    public function pauseRule(PauseRuleRequest $request, MembershipProduct $membershipProduct)
    {
        if ($membershipProduct->center_id !== $this->getCurrentCenterOrFail()->id) {
            return $this->failed(self::NOT_CURRENT_CENTER_UPDATE_MESSAGE);
        }

        $membershipProduct->update(['pause_rule' => $request->toPauseRule()]);

        return $this->success(MembershipProductResource::make($membershipProduct->refresh()));
    }

    private function isCurrentCenterProduct(MembershipProduct $membershipProduct): bool
    {
        return $membershipProduct->center_id === $this->getCurrentCenterOrFail()->id;
    }
}
