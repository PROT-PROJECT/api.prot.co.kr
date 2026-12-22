<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\MembershipProductRequest;
use App\Http\Resources\MembershipProductResource;
use App\Models\MembershipProduct;
use Illuminate\Database\Eloquent\Builder;

/*
 * 회원권 상품 관리. 상품은 대표가 만들어 등록이 없다.
 * 순서 위/아래는 공용 PATCH /api/admin/sequence 를 쓴다. 같은 센터 상품끼리만 자리를 바꾼다
 */
class MembershipProductController extends ApiController
{
    public function index(MembershipProductRequest $request)
    {
        $query = MembershipProduct::query()
            ->with('center')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where('name', 'like', '%' . $request->word . '%');
            })
            ->when($request->filled('is_visible'), function (Builder $query) use ($request) {
                $query->where('is_visible', $request->boolean('is_visible') ? 1 : 0);
            });

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (MembershipProductRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return MembershipProductResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(MembershipProduct $membershipProduct)
    {
        return $this->success(MembershipProductResource::make($membershipProduct->load('center')));
    }

    // 이미 등록한 회원권(Membership)의 이름, 기간, 가격은 바뀌지 않는다
    public function update(MembershipProductRequest $request, MembershipProduct $membershipProduct)
    {
        $membershipProduct->update([
            'name' => $request->name,
            'months' => $request->months,
            'price' => $request->price,
            'is_visible' => $request->boolean('is_visible') ? 1 : 0,
        ]);

        // 요청에서 글자로 온 숫자("3")가 응답에 그대로 나가지 않게 저장한 값을 다시 읽는다
        return $this->success(MembershipProductResource::make($membershipProduct->refresh()->load('center')));
    }

    // soft delete. 등록한 회원권은 산 때의 값으로 남는다
    public function destroy(MembershipProductRequest $request)
    {
        MembershipProduct::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
