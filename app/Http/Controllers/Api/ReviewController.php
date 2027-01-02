<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ReviewRequest;
use App\Http\Resources\ReviewResource;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Models\Trainer;
use Illuminate\Support\Facades\DB;

// 리뷰 카드 점 세 개 메뉴: 내가 쓴 리뷰는 삭제, 다른 회원의 리뷰는 신고 (정해야할것 확정된 것 회원-1 일부)
class ReviewController extends ApiController
{
    const NOT_REPORTABLE_MESSAGE = '신고할 수 없는 리뷰입니다.';

    /** 트레이너가 받은 공개 리뷰. 트레이너의 모든 센터 리뷰이고 나만 보기는 빠진다. 쓴 회원 이름은 가린다 ("이○○")
     */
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

    /** 다른 회원의 리뷰 신고. 지금 센터에서 볼 수 있는 트레이너의 공개 리뷰만 신고하고, 같은 리뷰는 한 번만 신고한다. 관리자 리뷰 목록이 신고 수로 거른다
     */
    public function report(Review $review)
    {
        $this->getTrainerViewingCenterOrFail($review->trainer);

        if ($review->is_private) {
            return $this->failed(self::NOT_REPORTABLE_MESSAGE);
        }

        if ($review->isWrittenBy(auth()->id())) {
            return $this->failed(Review::MY_REVIEW_REPORT_MESSAGE);
        }

        // 두 기기에서 동시에 신고해도 unique(review_id, user_id) 위반 500 대신 '이미 신고한 리뷰입니다.' 가 되게 리뷰 행을 잠그고 확인한다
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
