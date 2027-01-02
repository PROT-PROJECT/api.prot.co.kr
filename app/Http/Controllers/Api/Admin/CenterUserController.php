<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\CenterUserRequest;
use App\Http\Resources\CenterUserResource;
use App\Models\CenterUser;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 센터 회원 명부 관리. 명부 행은 대표 회원 추가와 회원 센터 고르기로 생겨 등록이 없다.
 * 앱 계정 연결(user_id)과 센터는 바꾸지 않는다. 공용 PATCH /api/admin/update 는 명부 행을 막는다 (목록 토글 칸이 없다)
 */
class CenterUserController extends ApiController
{
    public function index(CenterUserRequest $request)
    {
        $query = CenterUser::query()
            ->with('center')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where(fn (Builder $wordQuery) => $this->whereMaskedNameOrContact($wordQuery, $request->word));
            })
            // 가입일은 날짜 칸이라 날짜 글자로 비교한다
            ->when($request->filled('started_at'), function (Builder $query) use ($request) {
                $query->where('joined_on', '>=', Carbon::parse($request->started_at)->toDateString());
            })
            ->when($request->filled('ended_at'), function (Builder $query) use ($request) {
                $query->where('joined_on', '<=', Carbon::parse($request->ended_at)->toDateString());
            });

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (CenterUserRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return CenterUserResource::collection($query->paginate($request->per_page ?? 10));
    }

    // 지운(soft delete) 행도 연다. 이어진 회원 계정은 탈퇴한 계정도 싣는다 (user.deleted_at)
    public function show(CenterUser $centerUser)
    {
        return $this->success(CenterUserResource::make($centerUser->load(['center', 'user'])));
    }

    public function update(CenterUserRequest $request, CenterUser $centerUser)
    {
        $centerUser->update(['joined_on' => $request->joined_on]);

        return $this->success(CenterUserResource::make($centerUser->refresh()->load(['center', 'user'])));
    }

    /*
     * soft delete. 회원권, 이용권, 결제, 수업은 남는다
     * 대표 삭제와 같이 끝나지 않은 수업이 있는 회원은 막는다 (정해야할것 11-L). 지운 회원의 예정 수업은 트레이너 일정에 남고 수업 30분 전 알림도 간다.
     * 고른 회원 중 하나라도 걸리면 하나도 지우지 않는다
     */
    public function destroy(CenterUserRequest $request)
    {
        $rejectedMessage = DB::transaction(function () use ($request) {
            // 예약 수락(명부 행을 잡고 수업을 만든다)과 줄을 서게 명부 행을 잡은 뒤 끝나지 않은 수업을 본다
            $centerUsers = CenterUser::query()->whereIn('id', $request->ids)->orderBy('id')->lockForUpdate()->get();

            if ($centerUsers->contains(fn (CenterUser $centerUser) => $centerUser->hasUnfinishedLesson())) {
                return CenterUser::UNFINISHED_LESSON_MESSAGE;
            }

            $centerUsers->each->delete();

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }
}
