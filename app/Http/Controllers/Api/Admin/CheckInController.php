<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\CheckInRequest;
use App\Http\Resources\CheckInResource;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

// 출석 관리. 출석은 회원이 체크인으로 만들어 등록이 없다
class CheckInController extends ApiController
{
    public function index(CheckInRequest $request)
    {
        $query = CheckIn::query()
            ->with('centerUser')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('center_user_id'), function (Builder $query) use ($request) {
                $query->where('center_user_id', $request->center_user_id);
            })
            ->when($request->filled('started_at'), function (Builder $query) use ($request) {
                $query->where('checked_in_on', '>=', Carbon::parse($request->started_at)->toDateString());
            })
            ->when($request->filled('ended_at'), function (Builder $query) use ($request) {
                $query->where('checked_in_on', '<=', Carbon::parse($request->ended_at)->toDateString());
            });

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (CheckInRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return CheckInResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(CheckIn $checkIn)
    {
        return $this->success(CheckInResource::make($checkIn->load('centerUser')));
    }

    /** 입장, 퇴장 시각 수정. 입장한 날은 입장 시각의 날짜로 다시 채운다 (하루 한 번 입장 제약은 그대로다)
     * 퇴장 시각을 고치거나 비우면 자동 퇴장이 아니다. 관리자 화면은 퇴장 시각을 분까지 다시 보내서, 분까지 같으면 고치지 않은 것으로 보고 자동 퇴장을 그대로 둔다
     */
    public function update(CheckInRequest $request, CheckIn $checkIn)
    {
        $checkedInAt = Carbon::parse($request->checked_in_at);
        $checkedOutAt = $request->filled('checked_out_at') ? Carbon::parse($request->checked_out_at) : null;
        $isCheckOutKept = $checkedOutAt !== null
            && $checkIn->checked_out_at !== null
            && $checkedOutAt->format('Y-m-d H:i') === Carbon::parse($checkIn->checked_out_at)->format('Y-m-d H:i');

        $isDuplicated = CheckIn::query()
            ->where('center_user_id', $checkIn->center_user_id)
            ->where('checked_in_on', $checkedInAt->toDateString())
            ->whereKeyNot($checkIn->id)
            ->exists();

        if ($isDuplicated) {
            return $this->failed('그날 출석 기록이 이미 있습니다.');
        }

        $checkIn->update([
            'checked_in_at' => $checkedInAt->format('Y-m-d H:i:s'),
            'checked_out_at' => $checkedOutAt?->format('Y-m-d H:i:s'),
            'is_auto_checked_out' => $isCheckOutKept && $checkIn->isAutoCheckedOut() ? 1 : 0,
            'checked_in_on' => $checkedInAt->toDateString(),
        ]);

        // 출석한 날이 바뀌면 회원 성장(누적 XP, 출석일)도 바뀐다
        $checkIn->centerUser->user->refreshGrowth();

        return $this->success(CheckInResource::make($checkIn->refresh()->load('centerUser')));
    }

    // 다른 모델이 참조하지 않아 행을 지운다. 지운 출석의 회원은 성장(누적 XP, 출석일)을 다시 센다
    public function destroy(CheckInRequest $request)
    {
        $userIds = CenterUser::withTrashed()
            ->whereIn('id', CheckIn::query()->whereIn('id', $request->ids)->select('center_user_id'))
            ->pluck('user_id')
            ->unique();

        CheckIn::query()->whereIn('id', $request->ids)->delete();

        User::withTrashed()->whereIn('id', $userIds)->get()->each(fn (User $user) => $user->refreshGrowth());

        return $this->success();
    }
}
