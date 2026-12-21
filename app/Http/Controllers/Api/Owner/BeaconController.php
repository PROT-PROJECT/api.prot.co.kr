<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\BeaconRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use Illuminate\Support\Str;

class BeaconController extends ApiController
{
    public function update(BeaconRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $beaconUuid = Str::upper($request->beacon_uuid);
        $beaconMajor = $request->integer('beacon_major');

        if (Center::isBeaconTaken($beaconUuid, $beaconMajor, $center->id)) {
            return $this->failed('다른 헬스장이 쓰고 있는 비콘입니다. 비콘 설정 앱에서 UUID 나 Major 를 바꾼 뒤 다시 등록해주세요.');
        }

        $center->update(['beacon_uuid' => $beaconUuid, 'beacon_major' => $beaconMajor]);

        return $this->success(CenterResource::make($center));
    }

    public function destroy()
    {
        $center = $this->getCurrentCenterOrFail();

        $center->update(['beacon_uuid' => null, 'beacon_major' => null]);

        return $this->success(CenterResource::make($center));
    }
}
