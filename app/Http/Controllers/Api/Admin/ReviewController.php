<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\ReviewRequest;
use App\Http\Resources\ReviewResource;
use App\Models\Review;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 리뷰 관리. 리뷰는 회원이 수업 뒤 써서 등록이 없다. 글, 답글, 나만 보기만 고친다.
 * 공용 PATCH /api/admin/update 는 나만 보기만 바꾼다 (AdminUtilController)
 */
class ReviewController extends ApiController
{
    public function index(ReviewRequest $request)
    {
        // 신고 수(report_count)는 회원앱, 트레이너앱 리뷰 카드 메뉴의 신고하기로 쌓인다 (회원 신고와 트레이너 신고를 같이 센다). 신고된 리뷰는 나만 보기로 숨기거나 지운다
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

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (ReviewRequest 의 order_by)
        // 신고 수는 withCount 가 만든 reports_count 칸으로 정렬한다 (응답 이름은 report_count)
        $this->sortByRequest($query, $request, columns: ['report_count' => 'reports_count']);

        return ReviewResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Review $review)
    {
        return $this->success(ReviewResource::make($review->load(['trainer', 'centerUser', 'lesson'])->loadCount('reports')));
    }

    // 답글이 바뀌면 답글을 단 시각도 같이 맞춘다 (답글 대기, 답글 완료 탭이 답글로 나뉜다)
    public function update(ReviewRequest $request, Review $review)
    {
        $data = $request->validated();

        if ($request->boolean('hidden_by_admin')) {
            $review->update(['is_private' => 1, 'hidden_by_admin' => 1]);

            return $this->success(ReviewResource::make($review->load(['trainer', 'centerUser', 'lesson'])->loadCount('reports')));
        }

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

    // 행을 지운다. 그 수업은 다시 후기를 받을 수 있다
    public function destroy(ReviewRequest $request)
    {
        Review::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
