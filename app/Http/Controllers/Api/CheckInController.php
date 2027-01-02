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

// 회원 체크인 화면 (출석 달력, 최근 출석)과 입장. 퇴장은 회원이 운동을 끝낸 시각으로 남고(CenterUser::checkOutAfterWorkout, 사용자 결정 12-15),
// 운동을 끝내지 않은 출석은 입장 6시간 뒤 check-ins:close-open 명령이 남긴다 (사용자 지시 12-09)
class CheckInController extends ApiController
{
    /** 지금 센터 출석 목록. 최신 입장부터 온다
     */
    public function index(CheckInRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $checkIns = CheckIn::query()
            ->where('center_user_id', $centerUser->id)
            ->when($request->filled('month'), function (Builder $query) use ($request) {
                // createFromFormat('Y-m') 은 비운 날을 오늘 날짜로 채워 31일에 4월을 열면 5월 1일로 넘어간다. 1일로 읽는다
                $month = Carbon::parse("{$request->month}-01");

                $query->whereBetween('checked_in_on', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()]);
            })
            ->with(['xpHistories', 'pointHistories'])
            ->latest('checked_in_at')
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        // 최근 출석 행의 그날 운동 부위, 유형과 운동 시간 (Figma 수정본 1:5858)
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

        // 비콘이 있는 센터는 비콘으로만 체크인한다. 체크인 QR 은 비콘이 없는 센터에서만 쓴다 (사용자 지시 12-11)
        if ($method === CheckInMethod::QR && $centerUser->center->hasBeacon()) {
            return $this->failed('이 헬스장은 앱에서 비콘으로 체크인합니다.');
        }

        // 다른 센터의 QR 이거나 다시 발급하기 전 QR 이다. 시간 차로 값을 맞혀 보지 못하게 hash_equals 로 비교한다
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

        // 감지한 비콘의 minor 와 신호 세기는 비콘 체크인만 남긴다. QR 체크인은 같이 보내도 남기지 않는다 (CheckInRequest)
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
