<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\NoticeType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\NoticeRequest;
use App\Http\Resources\NoticeResource;
use App\Models\Notice;
use App\Models\NoticeView;
use Illuminate\Database\Eloquent\Builder;

/*
 * 대표 공지 이벤트 목록(숫자 카드, 분류 탭 건수, 표)과 게시글 작성, 수정, 삭제. 지금 센터의 글만 다룬다.
 * 임시저장, 예약, 종료 글도 보인다 (회원앱, 트레이너앱에는 게시중 글만 보인다)
 */
class NoticeController extends ApiController
{
    const NOT_MY_CENTER_SHOW_MESSAGE = '자기 센터 게시글만 볼 수 있습니다.';

    const NOT_MY_CENTER_UPDATE_MESSAGE = '자기 센터 게시글만 수정할 수 있습니다.';

    const NOT_MY_CENTER_DESTROY_MESSAGE = '자기 센터 게시글만 삭제할 수 있습니다.';

    /** 숫자 카드와 분류 탭 건수. 지금 센터의 지우지 않은 글로 센다.
     * 조회수는 지운 글의 조회도 넣어 달마다 센다 (전월 대비 증감률은 프론트가 두 값으로 계산한다)
     */
    public function summary()
    {
        $center = $this->getCurrentCenterOrFail();
        $noticeQuery = fn () => Notice::query()->where('center_id', $center->id);
        $viewQuery = fn () => NoticeView::query()->whereHas('notice', fn (Builder $viewedNoticeQuery) => $viewedNoticeQuery->where('center_id', $center->id));
        $monthStartedOn = today()->startOfMonth();

        return $this->success([
            'total_count' => $noticeQuery()->count(),
            'this_month_count' => $noticeQuery()->whereWithinDays('created_at', $monthStartedOn->toDateString(), today()->toDateString())->count(),
            'published_count' => $noticeQuery()->published()->count(),
            'scheduled_count' => $noticeQuery()->scheduled()->count(),
            // 분류 탭 건수는 임시저장도 센다 (Figma 탭 공지사항 4 에 임시저장 행이 들어 있다)
            'notice_count' => $noticeQuery()->where('type', NoticeType::NOTICE)->count(),
            'event_count' => $noticeQuery()->where('type', NoticeType::EVENT)->count(),
            'draft_count' => $noticeQuery()->draft()->count(),
            'this_month_view_count' => $viewQuery()->whereBetween('viewed_on', [$monthStartedOn->toDateString(), today()->toDateString()])->count(),
            'last_month_view_count' => $viewQuery()->whereBetween('viewed_on', [$monthStartedOn->copy()->subMonthNoOverflow()->toDateString(), $monthStartedOn->copy()->subDay()->toDateString()])->count(),
        ]);
    }

    /** 목록. 분류 탭(type, 임시저장은 status DRAFT), 상태, 제목 검색으로 거르고 최신순(작성 시각 역순)이다. 정렬을 고르는 목록이 없어 하나로 둔다
     */
    public function index(NoticeRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $notices = Notice::query()
            ->where('center_id', $center->id)
            ->filterBy($request->validated())
            ->with('owner')
            ->withCount('views')
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return NoticeResource::collection($notices);
    }

    /** 게시, 예약, 임시저장. 작성자는 로그인한 대표다 (대표 경로는 BaseFormRequest 가 user_id 를 채우지 않는다)
     */
    public function store(NoticeRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $result = Notice::saveFrom(new Notice(['center_id' => $center->id, 'owner_id' => auth()->id()]), $request->validated());

        return $this->respondSaved($result);
    }

    /** 수정 폼 값 (첨부 이미지, 노출 대상, 푸시 알림 발송, 기간 포함)
     */
    public function show(Notice $notice)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($notice->center_id !== $center->id) {
            return $this->failed(self::NOT_MY_CENTER_SHOW_MESSAGE);
        }

        return $this->success(NoticeResource::make($notice));
    }

    /** 수정과 게시 상태 바꾸기. 이미 게시된 글을 게시중으로 고치면 게시 시각은 그대로다. 작성자는 바뀌지 않는다
     */
    public function update(NoticeRequest $request, Notice $notice)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($notice->center_id !== $center->id) {
            return $this->failed(self::NOT_MY_CENTER_UPDATE_MESSAGE);
        }

        return $this->respondSaved(Notice::saveFrom($notice, $request->validated()));
    }

    /** 삭제 (soft delete). 회원, 트레이너, 대표 목록에서 빠지고 조회 기록은 남는다 (지난 달 조회수가 줄지 않게)
     */
    public function destroy(Notice $notice)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($notice->center_id !== $center->id) {
            return $this->failed(self::NOT_MY_CENTER_DESTROY_MESSAGE);
        }

        $notice->delete();

        return $this->success();
    }

    // 저장하지 못한 문구는 failed 로, 저장한 글은 다시 읽어 돌려준다 (요청에서 글자로 온 값이 그대로 나가지 않게)
    private function respondSaved(Notice|string $result)
    {
        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(NoticeResource::make($result->refresh()));
    }
}
