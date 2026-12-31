<?php

namespace App\Http\Controllers\Api;

use App\Enums\CheckInMethod;
use App\Http\Requests\CheckInRequest;
use App\Http\Resources\CheckInResource;
use App\Http\Resources\CheckInRewardResource;
use App\Models\CheckIn;
use App\Models\MembershipPause;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class CheckInController extends ApiController
{
    public function index(CheckInRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $checkIns = CheckIn::query()
            ->where('center_user_id', $centerUser->id)
            ->when($request->filled('month'), function (Builder $query) use ($request) {
                $month = Carbon::parse("{$request->month}-01");

                $query->whereBetween('checked_in_on', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()]);
            })
            ->with(['xpHistories', 'pointHistories'])
            ->latest('checked_in_at')
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        CheckIn::loadDayWorkouts($checkIns->getCollection());

        return CheckInResource::collection($checkIns);
    }

    public function reward()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        return $this->success(CheckInRewardResource::make(['user' => auth()->user(), 'center' => $centerUser->center]));
    }

    public function store(CheckInRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $method = $request->filled('check_in_code') ? CheckInMethod::QR : CheckInMethod::BEACON;

        if ($method === CheckInMethod::QR && $centerUser->center->hasBeacon()) {
            return $this->failed('이 헬스장은 앱에서 비콘으로 체크인합니다.');
        }

        if ($method === CheckInMethod::QR && !hash_equals($centerUser->center->check_in_code, $request->check_in_code)) {
            return $this->failed('지금 헬스장의 체크인 QR 코드가 아닙니다.');
        }

        // 비콘 감지는 위치 이용이라 동의하지 않았거나 철회한 회원의 감지 값은 받지 않는다. QR 출석은 그대로 된다
        if ($method === CheckInMethod::BEACON && auth()->user()->location_agreed_at === null) {
            return $this->failed(CheckIn::LOCATION_AGREEMENT_REQUIRED_MESSAGE);
        }

        $beaconRejectedMessage = $method === CheckInMethod::BEACON
            ? $centerUser->center->getBeaconRejectedMessage($request->beacon_uuid, $request->filled('beacon_major') ? (int) $request->beacon_major : null)
            : null;

        if ($beaconRejectedMessage !== null) {
            return $this->failed($beaconRejectedMessage);
        }

        if (MembershipPause::isPausedToday($centerUser->id)) {
            return $this->failed('휴회 중에는 체크인할 수 없어요. 휴회를 해제하면 바로 이용할 수 있어요.');
        }

        // PT 이용권만으로는 입장할 수 없다. 이 지점의 시설 회원권이 있어야 한다
        if (!$centerUser->memberships()->alive()->exists()) {
            return $this->failed(CheckIn::NO_MEMBERSHIP_MESSAGE);
        }

        $isBeaconCheckIn = $method === CheckInMethod::BEACON;
        $checkIn = $centerUser->checkIn(
            $method,
            $isBeaconCheckIn && $request->filled('beacon_minor') ? (int) $request->beacon_minor : null,
            $isBeaconCheckIn && $request->filled('beacon_rssi') ? (int) $request->beacon_rssi : null,
        );

        if (!$checkIn) {
            // 체크인을 만드는 사이 동의를 철회했으면 그 안내를 한다
            $isWithdrawn = $isBeaconCheckIn && auth()->user()->refresh()->location_agreed_at === null;

            return $this->failed($isWithdrawn ? CheckIn::LOCATION_AGREEMENT_REQUIRED_MESSAGE : CheckIn::ALREADY_CHECKED_IN_MESSAGE);
        }

        return $this->success(CheckInResource::make($checkIn));
    }
}
