<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\MembershipRequest;
use App\Http\Resources\MembershipResource;
use App\Models\Membership;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/*
 * 회원이 가진 회원권 관리. 회원권은 대표 회원 등록(11)이 만들어 등록이 없다.
 * 기간만 고치고 이름, 가격, 결제는 산 때의 값이라 바꾸지 않는다. 공용 PATCH /api/admin/update 는 회원권을 막는다
 */
class MembershipController extends ApiController
{
    public function index(MembershipRequest $request)
    {
        $query = Membership::query()
            ->with(['center', 'centerUser'])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('center_user_id'), function (Builder $query) use ($request) {
                $query->where('center_user_id', $request->center_user_id);
            })
            // 종료일은 날짜 칸이라 날짜 글자로 비교한다
            ->when($request->filled('started_at'), function (Builder $query) use ($request) {
                $query->where('ended_on', '>=', Carbon::parse($request->started_at)->toDateString());
            })
            ->when($request->filled('ended_at'), function (Builder $query) use ($request) {
                $query->where('ended_on', '<=', Carbon::parse($request->ended_at)->toDateString());
            });

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (MembershipRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return MembershipResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Membership $membership)
    {
        return $this->success(MembershipResource::make($membership->load(['center', 'centerUser'])));
    }

    public function update(MembershipRequest $request, Membership $membership)
    {
        $membership->update([
            'started_on' => $request->started_on,
            'ended_on' => $request->ended_on,
        ]);

        return $this->success(MembershipResource::make($membership->refresh()->load(['center', 'centerUser'])));
    }

    // soft delete. 결제는 남는다 (결제의 회원권 관계는 withTrashed)
    public function destroy(MembershipRequest $request)
    {
        Membership::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
