<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\NoticeRequest;
use App\Http\Resources\NoticeResource;
use App\Models\Notice;
use App\Models\NoticeView;
use Illuminate\Http\Exceptions\HttpResponseException;

/*
 * 회원앱 소식(전체, 공지사항, 이벤트 탭과 배너)과 게시글. 지금 센터의 게시중 글 가운데 노출 대상이 맞는 글만 본다 (정해야할것 13-B, 13-C).
 * 03 회원앱 홈 공지 2행도 목록을 type NOTICE, per_page 2 로 부른다
 */
class NoticeController extends ApiController
{
    /** 목록. 분류(type), 상단 배너(is_banner), 제목 검색어(word)로 거르고 게시 시각 역순이다
     */
    public function index(NoticeRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $notices = Notice::query()
            ->visibleIn($centerUser->center_id, Notice::getUserAudiences($centerUser))
            ->filterBy($request->validated())
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return NoticeResource::collection($notices);
    }

    /** 게시글. 목록과 같은 볼 수 있는 조건을 확인한다. 상세를 읽는 것만으로는 조회수가 오르지 않는다
     */
    public function show(Notice $notice)
    {
        $this->checkViewableOrFail($notice);

        return $this->success(NoticeResource::make($notice));
    }

    /** 조회수 올리기. 게시글 화면이 브라우저에서 열렸을 때 부르고, 같은 계정은 하루 한 번만 센다 (정해야할것 13-F)
     */
    public function view(Notice $notice)
    {
        $this->checkViewableOrFail($notice);

        NoticeView::record($notice, auth()->user());

        return $this->success();
    }

    // 지금 센터 명부 행이 없으면 failed('선택한 헬스장이 없습니다.'), 볼 수 없는 글이면 failed('볼 수 없는 게시글입니다.') 응답으로 요청을 끝낸다
    private function checkViewableOrFail(Notice $notice): void
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $isViewable = Notice::query()
            ->whereKey($notice->id)
            ->visibleIn($centerUser->center_id, Notice::getUserAudiences($centerUser))
            ->exists();

        if (!$isViewable) {
            throw new HttpResponseException($this->failed(Notice::NOT_VIEWABLE_MESSAGE));
        }
    }
}
