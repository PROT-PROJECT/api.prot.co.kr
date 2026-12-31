<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\PtProductRequest;
use App\Http\Resources\PtProductResource;
use App\Models\PtProduct;
use Illuminate\Database\Eloquent\Builder;

/*
 * PT 상품 관리. 상품은 트레이너, 대표가 만들어 등록이 없다. 목록 배지 토글(is_visible)은 공용 PATCH /api/admin/update 를 쓰고,
 * 판매 가격과 종류는 공용 수정이 막아 이 컨트롤러의 update 로만 바꾼다 (가격으로 종류를 다시 정한다).
 * 순서 위/아래는 공용 PATCH /api/admin/sequence 를 쓴다. 같은 센터 상품끼리만 자리를 바꾼다
 */
class PtProductController extends ApiController
{
    public function index(PtProductRequest $request)
    {
        $query = PtProduct::query()
            ->with(['trainer', 'center'])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('trainer_id'), function (Builder $query) use ($request) {
                $query->where('trainer_id', $request->trainer_id);
            })
            ->when($request->filled('type'), function (Builder $query) use ($request) {
                $query->where('type', $request->type);
            })
            ->when($request->filled('is_visible'), function (Builder $query) use ($request) {
                $query->where('is_visible', $request->boolean('is_visible') ? 1 : 0);
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where('name', 'like', '%' . $request->word . '%');
            });

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (PtProductRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return PtProductResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(PtProduct $ptProduct)
    {
        return $this->success(PtProductResource::make($ptProduct->load(['trainer', 'center'])));
    }

    // 이미 만든 PT 이용권, 결제의 이름, 가격, 횟수는 바뀌지 않는다
    public function update(PtProductRequest $request, PtProduct $ptProduct)
    {
        $ptProduct->update([
            'type' => PtProduct::getTypeByPrice((int) $request->price),
            'name' => $request->name,
            'subtitle' => $request->subtitle,
            'lesson_count' => $request->lesson_count,
            'lesson_minutes' => $request->lesson_minutes,
            'price' => $request->price,
            'valid_months' => $ptProduct->valid_days === null ? $request->valid_months : 0,
            'is_visible' => $request->boolean('is_visible') ? 1 : 0,
        ]);

        // 요청에서 글자로 온 숫자("15")가 응답에 그대로 나가지 않게 저장한 값을 다시 읽는다
        return $this->success(PtProductResource::make($ptProduct->refresh()->load(['trainer', 'center'])));
    }

    // soft delete. 만든 PT 이용권은 산 때의 값으로 남는다
    public function destroy(PtProductRequest $request)
    {
        PtProduct::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
