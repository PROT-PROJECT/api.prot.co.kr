<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\BeaconRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use Illuminate\Support\Str;

/*
 * 대표 지금 센터의 체크인 비콘 (설정 체크인 비콘 카드, 사용자 지시 12-11, 정해야할것 04-G).
 * 비콘을 등록한 센터는 회원이 앱 비콘으로만 체크인하고 체크인 QR 로는 체크인할 수 없다. 해제하면 체크인 QR 로 체크인한다 (CheckInController::store).
 * 관리자도 센터 수정에서 넣는다 (Admin\CenterController::update). 등록과 해제 모두 지금 센터 정보를 돌려준다
 */
class BeaconController extends ApiController
{
    /** 비콘 등록, 변경. UUID 는 기기마다 대소문자가 달라 대문자로 맞춰 저장하고, 다른 센터(내 다른 지점 포함) 비콘과 겹치면 받지 않는다
     */
    public function update(BeaconRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $beaconUuid = Str::upper($request->beacon_uuid);
        $beaconMajor = $request->integer('beacon_major');

        // 겹치면 한 비콘으로 두 센터에 체크인된다. 같은 제조사 비콘은 기본 UUID 가 같아서 보통 Major 로 나누고,
        // 관리자가 Major 를 비워둔 센터와 같은 UUID 면 어느 Major 로도 겹쳐서 UUID 를 바꿔야 한다
        if (Center::isBeaconTaken($beaconUuid, $beaconMajor, $center->id)) {
            return $this->failed('다른 헬스장이 쓰고 있는 비콘입니다. 비콘 설정 앱에서 UUID 나 Major 를 바꾼 뒤 다시 등록해주세요.');
        }

        $center->update(['beacon_uuid' => $beaconUuid, 'beacon_major' => $beaconMajor]);

        return $this->success(CenterResource::make($center));
    }

    /** 비콘 등록 해제. 회원은 체크인 QR 로 체크인한다
     */
    public function destroy()
    {
        $center = $this->getCurrentCenterOrFail();

        $center->update(['beacon_uuid' => null, 'beacon_major' => null]);

        return $this->success(CenterResource::make($center));
    }
}
