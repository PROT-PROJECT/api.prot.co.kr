<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\HqNoticeRequest;
use App\Http\Resources\HqNoticeResource;
use App\Models\HqNotice;
use Illuminate\Support\Facades\DB;

// 본사 공지. 관리자가 쓰고 지우며, 대표는 읽는다. 대상 지점의 대표에게만 보이고 게시 시작일에 알림이 간다 (고치기는 없고 지우고 다시 쓴다)
class HqNoticeController extends ApiController
{
    // 관리자는 전부, 대표는 지금 지점이 대상이고 게시 기간 안인 것만 본다
    public function index()
    {
        $query = HqNotice::query()->when(request()->is('api/owner/*'), fn ($q) => $q->visibleTo($this->getCurrentCenterOrFail()));

        return HqNoticeResource::collection($query->orderByDesc('id')->paginate(20));
    }

    public function store(HqNoticeRequest $request)
    {
        $notice = DB::transaction(function () use ($request) {
            $notice = HqNotice::query()->create([
                ...$request->only(['title', 'body', 'ends_on']),
                'center_ids' => $request->filled('center_ids') ? array_map('intval', $request->center_ids) : null,
                'starts_on' => $request->starts_on ?? today()->toDateString(),
            ]);
            // 게시 시작일이 뒤면 그날 hq-notices:publish 가 보낸다
            if (!$notice->starts_on->isAfter(today())) {
                $notice->notifyOwners();
            }

            return $notice;
        });

        return $this->success(HqNoticeResource::make($notice));
    }

    // soft delete. 이미 보낸 알림은 남는다
    public function destroy(HqNotice $hqNotice)
    {
        $hqNotice->delete();

        return $this->success();
    }
}
