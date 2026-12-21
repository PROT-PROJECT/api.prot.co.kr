<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\UserCouponStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\UserCouponRequest;
use App\Http\Resources\UserCouponResource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Owner;
use App\Models\UserCoupon;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class UserCouponController extends ApiController
{
    public function summary(UserCouponRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        [$startedOn, $endedOn] = $this->getPeriod($request);

        $usedQuery = $this->tabQuery($center, UserCouponRequest::TAB_USED, $startedOn, $endedOn);

        return $this->success([
            'started_at' => $startedOn,
            'ended_at' => $endedOn,
            'issued_count' => $this->tabQuery($center, UserCouponRequest::TAB_ISSUED, $startedOn, $endedOn)->count(),
            'used_count' => $usedQuery->clone()->count(),
            'used_discount_amount' => (int) $usedQuery->clone()->sum('discount_amount'),
            'expired_count' => $this->tabQuery($center, UserCouponRequest::TAB_EXPIRED, $startedOn, $endedOn)->count(),
        ]);
    }

    public function index(UserCouponRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        [$startedOn, $endedOn] = $this->getPeriod($request);

        $orderColumn = match ($request->tab) {
            UserCouponRequest::TAB_ISSUED => 'issued_at',
            UserCouponRequest::TAB_USED => 'used_at',
            UserCouponRequest::TAB_EXPIRED => 'valid_until',
        };

        $userCoupons = $this->tabQuery($center, $request->tab, $startedOn, $endedOn)
            ->withCenterUserName()
            ->with(['payment', 'revokedOwner'])
            ->when($request->filled('word'), fn (Builder $query) => $query->whereIn('user_id', CenterUser::withTrashed()
                ->select('user_id')
                ->where('center_id', $center->id)
                ->where('name', 'like', '%' . $request->word . '%')))
            ->orderByDesc($orderColumn)
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return UserCouponResource::collection($userCoupons);
    }

    public function revoke(UserCouponRequest $request, UserCoupon $userCoupon)
    {
        $center = $this->getCurrentCenterOrFail();

        if ((int) $userCoupon->center_id !== (int) $center->id) {
            return $this->failed('자기 헬스장 쿠폰만 회수할 수 있습니다.');
        }

        $owner = auth()->user();
        $result = UserCoupon::revoke($userCoupon->id, $owner, $request->reason);

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(UserCouponResource::make(UserCoupon::query()->withCenterUserName()->with(['payment', 'revokedOwner'])->findOrFail($result->id)));
    }

    private function getPeriod(UserCouponRequest $request): array
    {
        return [
            Carbon::parse($request->started_at ?? today()->startOfMonth())->toDateString(),
            Carbon::parse($request->ended_at ?? today())->toDateString(),
        ];
    }

    private function tabQuery(Center $center, string $tab, string $startedOn, string $endedOn): Builder
    {
        $query = UserCoupon::query()->where('center_id', $center->id);

        return match ($tab) {
            UserCouponRequest::TAB_ISSUED => $query->whereWithinDays('issued_at', $startedOn, $endedOn),
            UserCouponRequest::TAB_USED => $query->whereStatus(UserCouponStatus::USED, today())->whereWithinDays('used_at', $startedOn, $endedOn),
            UserCouponRequest::TAB_EXPIRED => $query->whereStatus(UserCouponStatus::EXPIRED, today())->whereBetween('valid_until', [$startedOn, $endedOn]),
        };
    }
}
