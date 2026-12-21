<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\ReviewRequest;
use App\Http\Resources\ReviewResource;
use App\Models\Review;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ReviewController extends ApiController
{
    public function index(ReviewRequest $request)
    {
        $query = Review::query()
            ->with(['trainer', 'centerUser', 'lesson'])
            ->withCount('reports')
            ->when($request->filled('is_reported'), function (Builder $query) use ($request) {
                $request->boolean('is_reported') ? $query->reported() : $query->whereDoesntHave('reports');
            })
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('trainer_id'), function (Builder $query) use ($request) {
                $query->where('trainer_id', $request->trainer_id);
            })
            ->when($request->filled('is_private'), function (Builder $query) use ($request) {
                $query->where('is_private', (int) $request->boolean('is_private'));
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where('content', 'like', '%' . $request->word . '%');
            })
            ->whereWithinDays('created_at', $request->started_at, $request->ended_at);

        $this->sortByRequest($query, $request, columns: ['report_count' => 'reports_count']);

        return ReviewResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Review $review)
    {
        return $this->success(ReviewResource::make($review->load(['trainer', 'centerUser', 'lesson'])->loadCount('reports')));
    }

    public function update(ReviewRequest $request, Review $review)
    {
        $data = $request->validated();

        DB::transaction(function () use ($data, $review) {
            $review->update([
                'content' => $data['content'],
                'is_private' => (int) $data['is_private'],
            ]);

            $reply = $data['reply'] ?? null;

            if ($reply !== $review->reply) {
                $review->updateReply($reply);
            }
        });

        return $this->success(ReviewResource::make($review->load(['trainer', 'centerUser', 'lesson'])->loadCount('reports')));
    }

    public function destroy(ReviewRequest $request)
    {
        Review::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
