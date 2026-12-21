<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\NoticeRequest;
use App\Http\Resources\NoticeResource;
use App\Models\Notice;
use Illuminate\Database\Eloquent\Builder;

class NoticeController extends ApiController
{
    public function index(NoticeRequest $request)
    {
        $query = Notice::query()
            ->with(['owner', 'center'])
            ->withCount('views')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->filterBy($request->validated())
            ->whereWithinDays('created_at', $request->started_at, $request->ended_at);

        $this->sortByRequest($query, $request);

        return NoticeResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Notice $notice)
    {
        return $this->success(NoticeResource::make($notice->load(['owner', 'center'])->loadCount('views')));
    }

    public function update(NoticeRequest $request, Notice $notice)
    {
        $result = Notice::saveFrom($notice, $request->validated());

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(NoticeResource::make($result->refresh()->load(['owner', 'center'])->loadCount('views')));
    }

    public function destroy(NoticeRequest $request)
    {
        Notice::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
