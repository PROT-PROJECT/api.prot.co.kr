<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\NoticeAudience;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\NoticeRequest;
use App\Http\Resources\NoticeResource;
use App\Models\Notice;
use App\Models\NoticeView;
use Illuminate\Http\Exceptions\HttpResponseException;

class NoticeController extends ApiController
{
    public function index(NoticeRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $notices = Notice::query()
            ->visibleIn($center->id, [NoticeAudience::TRAINER])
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

    public function view(Notice $notice)
    {
        $this->checkViewableOrFail($notice);

        NoticeView::record($notice, auth()->user());

        return $this->success();
    }

    private function checkViewableOrFail(Notice $notice): void
    {
        $center = $this->getCurrentCenterOrFail();

        $isViewable = Notice::query()
            ->whereKey($notice->id)
            ->visibleIn($center->id, [NoticeAudience::TRAINER])
            ->exists();

        if (!$isViewable) {
            throw new HttpResponseException($this->failed(Notice::NOT_VIEWABLE_MESSAGE));
        }
    }
}
