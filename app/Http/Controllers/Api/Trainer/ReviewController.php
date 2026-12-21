<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\ReviewRequest;
use App\Http\Resources\ReviewResource;
use App\Models\Review;
use App\Models\ReviewReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ReviewController extends ApiController
{
    public function index(ReviewRequest $request)
    {
        $reviews = Review::query()
            ->with(['lesson', 'centerUser'])
            ->where('trainer_id', auth()->id())
            ->when($request->filled('tab'), function (Builder $query) use ($request) {
                $query->whereTab($request->tab);
            })
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return ReviewResource::collection($reviews);
    }

    public function summary()
    {
        $reviewQuery = fn () => Review::query()->where('trainer_id', auth()->id());

        $total = $reviewQuery()->count();
        $repliedCount = $reviewQuery()->whereNotNull('reply')->count();

        return $this->success([
            'total' => $total,
            'waiting_count' => $total - $repliedCount,
            'replied_count' => $repliedCount,
            'private_count' => $reviewQuery()->where('is_private', 1)->count(),
            'reply_rate' => $total === 0 ? 0 : (int) round($repliedCount / $total * 100),
        ]);
    }

    public function reply(ReviewRequest $request, Review $review)
    {
        if ($review->trainer_id !== auth()->id()) {
            return $this->failed(Review::NOT_MY_REVIEW_MESSAGE);
        }

        $review->updateReply($request->reply);

        return $this->success(ReviewResource::make($review->load(['lesson', 'centerUser'])));
    }

    public function deleteReply(Review $review)
    {
        if ($review->trainer_id !== auth()->id()) {
            return $this->failed(Review::NOT_MY_REVIEW_MESSAGE);
        }

        if ($review->reply === null) {
            return $this->failed('지울 답글이 없습니다.');
        }

        $review->updateReply(null);

        return $this->success(ReviewResource::make($review->load(['lesson', 'centerUser'])));
    }

    public function updatePrivate(ReviewRequest $request, Review $review)
    {
        if ($review->trainer_id !== auth()->id()) {
            return $this->failed(Review::NOT_MY_REVIEW_MESSAGE);
        }

        $review->update(['is_private' => (int) $request->boolean('is_private')]);

        return $this->success(ReviewResource::make($review->load(['lesson', 'centerUser'])));
    }

    public function report(Review $review)
    {
        if ($review->trainer_id !== auth()->id()) {
            return $this->failed(Review::NOT_MY_REVIEW_MESSAGE);
        }

        $result = DB::transaction(function () use ($review) {
            Review::query()->lockForUpdate()->findOrFail($review->id);

            if ($review->reports()->where('trainer_id', auth()->id())->exists()) {
                return ReviewReport::ALREADY_REPORTED_MESSAGE;
            }

            return $review->reports()->create(['trainer_id' => auth()->id()]);
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success();
    }
}
