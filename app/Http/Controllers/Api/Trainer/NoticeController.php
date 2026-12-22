<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\NoticeAudience;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\NoticeRequest;
use App\Http\Resources\NoticeResource;
use App\Models\Notice;
use App\Models\NoticeView;
use Illuminate\Http\Exceptions\HttpResponseException;

/*
 * 트레이너앱 헬스장 소식과 게시글. 지금 센터의 게시중 글 가운데 노출 대상에 전체 회원이나 트레이너가 있는 글만 본다 (정해야할것 13-C).
 * 근무하는 다른 센터 글은 그 센터를 지금 센터로 고르면 본다
 */
class NoticeController extends ApiController
{
    /** 목록. 회원 소식과 같은 조건(분류, 상단 배너, 제목 검색어)과 정렬이다
     */
    public function index(NoticeRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $notices = Notice::query()
            ->visibleIn($center->id, NoticeAudience::getTrainerValues())
            ->filterBy($request->validated())
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return NoticeResource::collection($notices);
    }

    public function show(Notice $notice)
    {
        $this->checkViewableOrFail($notice);

        return $this->success(NoticeResource::make($notice));
    }

    /** 조회수 올리기. 같은 트레이너 계정은 하루 한 번만 센다. 회원과 id 가 같아도 계정 종류가 달라 따로 센다
     */
    public function view(Notice $notice)
    {
        $this->checkViewableOrFail($notice);

        NoticeView::record($notice, auth()->user());

        return $this->success();
    }

    // 지금 센터가 없으면 failed('선택한 헬스장이 없습니다.'), 볼 수 없는 글이면 failed('볼 수 없는 게시글입니다.') 응답으로 요청을 끝낸다
    private function checkViewableOrFail(Notice $notice): void
    {
        $center = $this->getCurrentCenterOrFail();

        $isViewable = Notice::query()
            ->whereKey($notice->id)
            ->visibleIn($center->id, NoticeAudience::getTrainerValues())
            ->exists();

        if (!$isViewable) {
            throw new HttpResponseException($this->failed(Notice::NOT_VIEWABLE_MESSAGE));
        }
    }
}
