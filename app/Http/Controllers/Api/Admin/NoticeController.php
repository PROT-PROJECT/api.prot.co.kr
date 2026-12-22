<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\NoticeRequest;
use App\Http\Resources\NoticeResource;
use App\Models\Notice;
use Illuminate\Database\Eloquent\Builder;

/*
 * 공지, 이벤트 관리. 글은 대표가 센터 글로 써서 등록이 없다. 상단 배너는 3개 확인을, 푸시 알림 발송은 게시 알림 사건을 거쳐야 해서
 * 목록 토글을 두지 않고(ADMIN_TOGGLE_FIELDS 없음) 이 수정 API 로 바꾼다. 공용 PATCH /api/admin/update 는 게시글을 막는다 (정해야할것 00-20)
 */
class NoticeController extends ApiController
{
    public function index(NoticeRequest $request)
    {
        // 분류, 게시 상태, 제목은 대표 목록과 같은 거르기다. 기간은 작성일(created_at)이다
        $query = Notice::query()
            ->with(['owner', 'center'])
            ->withCount('views')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->filterBy($request->validated())
            ->whereWithinDays('created_at', $request->started_at, $request->ended_at);

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (NoticeRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return NoticeResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Notice $notice)
    {
        return $this->success(NoticeResource::make($notice->load(['owner', 'center'])->loadCount('views')));
    }

    /** 대표 수정과 같은 규칙이다 (게시 시각, 예약 시각, 상단 배너 3개, 게시 알림). 센터와 작성자(owner_id)는 바꾸지 않는다.
     * 관리자는 대표 계정이 아니라 작성자 칸에 들어갈 수 없고, 대표 목록의 작성자는 글을 쓴 대표로 남는다
     */
    public function update(NoticeRequest $request, Notice $notice)
    {
        $result = Notice::saveFrom($notice, $request->validated());

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(NoticeResource::make($result->refresh()->load(['owner', 'center'])->loadCount('views')));
    }

    // soft delete. 조회 기록과 게시 알림은 남는다
    public function destroy(NoticeRequest $request)
    {
        Notice::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
