<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ReviewRequest;
use App\Http\Resources\ReviewResource;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Models\Trainer;
use Illuminate\Support\Facades\DB;

class ReviewController extends ApiController
{
    const NOT_REPORTABLE_MESSAGE = '신고할 수 없는 리뷰입니다.';

    public function index(ReviewRequest $request, Trainer $trainer)
    {
        $this->getCurrentCenterUserOrFail();
        $this->getTrainerViewingCenterOrFail($trainer);

        $reviews = Review::query()
            ->with(['lesson', 'centerUser'])
            ->where('trainer_id', $trainer->id)
            ->public()
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return ReviewResource::collection($reviews);
    }

    public function destroy(Review $review)
    {
        if (!$review->isWrittenBy(auth()->id())) {
            return $this->failed(Review::NOT_MY_WRITTEN_REVIEW_MESSAGE);
        }

        $review->delete();

        return $this->success();
    }

    public function report(Review $review)
    {
        $this->getTrainerViewingCenterOrFail($review->trainer);

        if ($review->is_private) {
            return $this->failed(self::NOT_REPORTABLE_MESSAGE);
        }

        if ($review->isWrittenBy(auth()->id())) {
            return $this->failed(Review::MY_REVIEW_REPORT_MESSAGE);
        }

        $result = DB::transaction(function () use ($review) {
            Review::query()->lockForUpdate()->findOrFail($review->id);

            // 처리를 마친 신고가 있어도 다시 신고할 수 있다
            if ($review->reports()->where('user_id', auth()->id())->whereNull('handled_at')->exists()) {
                return ReviewReport::ALREADY_REPORTED_MESSAGE;
            }

            return $review->reports()->create(['user_id' => auth()->id()]);
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success();
    }
}
