<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\NoticeType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\NoticeRequest;
use App\Http\Resources\NoticeResource;
use App\Models\Notice;
use App\Models\NoticeView;
use Illuminate\Database\Eloquent\Builder;

class NoticeController extends ApiController
{
    const NOT_MY_CENTER_SHOW_MESSAGE = '자기 센터 게시글만 볼 수 있습니다.';

    const NOT_MY_CENTER_UPDATE_MESSAGE = '자기 센터 게시글만 수정할 수 있습니다.';

    const NOT_MY_CENTER_DESTROY_MESSAGE = '자기 센터 게시글만 삭제할 수 있습니다.';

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
            'notice_count' => $noticeQuery()->where('type', NoticeType::NOTICE)->count(),
            'event_count' => $noticeQuery()->where('type', NoticeType::EVENT)->count(),
            'draft_count' => $noticeQuery()->draft()->count(),
            'this_month_view_count' => $viewQuery()->whereBetween('viewed_on', [$monthStartedOn->toDateString(), today()->toDateString()])->count(),
            'last_month_view_count' => $viewQuery()->whereBetween('viewed_on', [$monthStartedOn->copy()->subMonthNoOverflow()->toDateString(), $monthStartedOn->copy()->subDay()->toDateString()])->count(),
        ]);
    }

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

    public function store(NoticeRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $result = Notice::saveFrom(new Notice(['center_id' => $center->id, 'owner_id' => auth()->id()]), $request->validated());

        return $this->respondSaved($result);
    }

    public function show(Notice $notice)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($notice->center_id !== $center->id) {
            return $this->failed(self::NOT_MY_CENTER_SHOW_MESSAGE);
        }

        return $this->success(NoticeResource::make($notice));
    }

    public function update(NoticeRequest $request, Notice $notice)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($notice->center_id !== $center->id) {
            return $this->failed(self::NOT_MY_CENTER_UPDATE_MESSAGE);
        }

        return $this->respondSaved(Notice::saveFrom($notice, $request->validated()));
    }

    public function destroy(Notice $notice)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($notice->center_id !== $center->id) {
            return $this->failed(self::NOT_MY_CENTER_DESTROY_MESSAGE);
        }

        $notice->delete();

        return $this->success();
    }

    private function respondSaved(Notice|string $result)
    {
        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(NoticeResource::make($result->refresh()));
    }
}
