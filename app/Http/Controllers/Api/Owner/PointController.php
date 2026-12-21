<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\PointReason;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\PointRequest;
use App\Http\Resources\CenterUserPointResource;
use App\Http\Resources\PointHistoryResource;
use App\Models\CenterUser;
use App\Models\Owner;
use App\Models\PointHistory;
use App\Models\User;
use App\Services\PointWallet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PointController extends ApiController
{
    public function index(PointRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $sumHistories = fn (string $column) => PointHistory::query()
            ->selectRaw("coalesce(sum({$column}), 0)")
            ->whereColumn('point_histories.user_id', 'center_users.user_id')
            ->where('point_histories.center_id', $center->id);

        $centerUsers = CenterUser::query()
            ->select('center_users.*')
            ->addSelect([
                'point_balance' => $sumHistories('remaining_point')->whereUsable(today()),
                'earned_point' => $sumHistories('point')->whereLot(),
                'used_point' => $sumHistories('point')->where('point', '<', 0)->where('reason', '!=', PointReason::EXPIRE),
                'expired_point' => $sumHistories('point')->where('reason', PointReason::EXPIRE),
            ])
            ->where('center_id', $center->id)
            ->whereNotNull('user_id')
            ->when($request->filled('word'), fn (Builder $query) => $query->where('name', 'like', '%' . $request->word . '%'))
            ->orderByDesc('point_balance')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($request->per_page ?? 10);

        return CenterUserPointResource::collection($centerUsers);
    }

    public function summary()
    {
        $center = $this->getCurrentCenterOrFail();

        return $this->success([
            'total_balance' => (int) PointHistory::query()->where('center_id', $center->id)->whereUsable(today())->sum('remaining_point'),
        ]);
    }

    public function histories(PointRequest $request, CenterUser $centerUser)
    {
        $center = $this->getCurrentCenterOrFail();

        if ((int) $centerUser->center_id !== (int) $center->id || $centerUser->user_id === null) {
            return $this->failed('자기 헬스장 앱 회원의 포인트만 볼 수 있습니다.');
        }

        $histories = PointHistory::query()
            ->with(['userCoupon', 'owner'])
            ->whereOwnedBy($centerUser->user_id, $center->id)
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return PointHistoryResource::collection($histories);
    }

    public function adjust(PointRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $owner = auth()->user();

        $centerUser = CenterUser::query()
            ->where('center_id', $center->id)
            ->whereNotNull('user_id')
            ->find($request->integer('center_user_id'));

        if (!$centerUser) {
            return $this->failed('회원앱 계정과 이어진 지금 헬스장 회원만 포인트를 조정할 수 있습니다.');
        }

        $point = $request->integer('point');

        $result = DB::transaction(function () use ($centerUser, $center, $owner, $point, $request) {
            User::withTrashed()->whereKey($centerUser->user_id)->lockForUpdate()->first();

            $wallet = new PointWallet($centerUser->user_id, $center->id);
            $attributes = ['memo' => $request->memo, 'owner_id' => $owner->id];

            if ($point > 0) {
                return $wallet->earn(PointReason::ADJUST, $point, $attributes);
            }

            $balance = $wallet->getBalance();

            if (-$point > $balance) {
                return '회원의 포인트 잔액(' . number_format($balance) . ' P)보다 많이 뺄 수 없습니다.';
            }

            return $wallet->spend(PointReason::ADJUST, -$point, $attributes);
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success([
            'point_history' => PointHistoryResource::make($result->load('owner')),
            'point_balance' => (new PointWallet($centerUser->user_id, $center->id))->getBalance(),
        ]);
    }
}
