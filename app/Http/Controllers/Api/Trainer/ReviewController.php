<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\ReviewRequest;
use App\Http\Resources\ReviewResource;
use App\Models\Review;
use App\Models\ReviewReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 트레이너 리뷰 관리 (요약 카드, 분류 탭, 태그 칩, 답글, 나만 보기)와 내 프로필 최근 리뷰. 모든 센터에서 받은 리뷰이고 나만 보기도 들어 있다.
 * 답글, 나만 보기는 회원앱, 트레이너앱 알림 항목이 없어 알림을 만들지 않는다. 신고는 관리자 리뷰 목록이 신고 수로 거른다
 */
class ReviewController extends ApiController
{
    /** 받은 리뷰 목록 (분류 탭, 태그). 쓴 회원 이름은 명부 이름 그대로다. 내 프로필 최근 리뷰는 per_page 2 이고 meta.total 이 "리뷰 N개" 다
     */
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

    /** 요약 카드(받은 후기, 답글률, 비공개), 분류 탭 개수, 태그 칩 개수. 받은 모든 리뷰로 센다
     */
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
            // 답글 완료 / 받은 후기를 백분율 정수로 반올림. 받은 후기가 없으면 0
            'reply_rate' => $total === 0 ? 0 : (int) round($repliedCount / $total * 100),
        ]);
    }

    /** 답글 달기, 고치기. 답글을 단 시각은 마지막으로 고친 시각이다
     */
    public function reply(ReviewRequest $request, Review $review)
    {
        if ($review->trainer_id !== auth()->id()) {
            return $this->failed(Review::NOT_MY_REVIEW_MESSAGE);
        }

        $review->updateReply($request->reply);

        return $this->success(ReviewResource::make($review->load(['lesson', 'centerUser'])));
    }

    /** 답글 지우기 (휴지통). 답글 대기 탭에 다시 나온다
     */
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

    /** 나만 보기 켜고 끄기. 켜면 회원 쪽 리뷰 목록, 리뷰 수, 평점에서 빠진다 (정해야할것 06-7)
     */
    public function updatePrivate(ReviewRequest $request, Review $review)
    {
        if ($review->trainer_id !== auth()->id()) {
            return $this->failed(Review::NOT_MY_REVIEW_MESSAGE);
        }

        // 그사이 관리자가 비공개했을 수 있어 행을 잠그고 다시 본다
        $isRejected = DB::transaction(function () use ($request, $review) {
            $locked = Review::query()->lockForUpdate()->findOrFail($review->id);

            if ($locked->hidden_by_admin && !$request->boolean('is_private')) {
                return true;
            }

            $review->update(['is_private' => (int) $request->boolean('is_private')]);

            return false;
        });

        if ($isRejected) {
            return $this->failed(Review::HIDDEN_BY_ADMIN_MESSAGE);
        }

        return $this->success(ReviewResource::make($review->load(['lesson', 'centerUser'])));
    }

    /** 받은 리뷰 신고 (리뷰 관리, 내 프로필 최근 리뷰 카드의 점 세 개 메뉴. 사용자 지시 12-02 Apple 1.2 심사 대응). 같은 리뷰는 한 번만 신고한다.
     * 나만 보기 리뷰도 트레이너에게는 보여서 신고할 수 있다. 관리자 리뷰 목록의 신고 수에 회원 신고와 같이 센다
     */
    public function report(Review $review)
    {
        if ($review->trainer_id !== auth()->id()) {
            return $this->failed(Review::NOT_MY_REVIEW_MESSAGE);
        }

        // 두 기기에서 동시에 신고해도 두 건이 생기지 않고 '이미 신고한 리뷰입니다.' 가 되게 리뷰 행을 잠그고 확인한다 (회원 신고와 같다)
        $result = DB::transaction(function () use ($review) {
            Review::query()->lockForUpdate()->findOrFail($review->id);

            // 처리를 마친 신고가 있어도 다시 신고할 수 있다
            if ($review->reports()->where('trainer_id', auth()->id())->whereNull('handled_at')->exists()) {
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
