<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationType;
use App\Http\Requests\HqNoticeRequest;
use App\Http\Resources\HqNoticeResource;
use App\Models\HqNotice;
use App\Models\Owner;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;

// 본사 공지. 관리자가 쓰고 지우며, 대표는 읽는다. 올리면 모든 대표에게 알림이 간다 (고치기는 없고 지우고 다시 쓴다)
class HqNoticeController extends ApiController
{
    public function index()
    {
        return HqNoticeResource::collection(HqNotice::query()->orderByDesc('id')->paginate(20));
    }

    public function store(HqNoticeRequest $request)
    {
        $notice = DB::transaction(function () use ($request) {
            $notice = HqNotice::query()->create($request->only(['title', 'body']));
            Notifier::send(Owner::query()->get(), NotificationType::OWNER_HQ_NOTICE, $notice->title, mb_strlen($notice->body) > 500 ? mb_substr($notice->body, 0, 497) . '...' : $notice->body);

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
