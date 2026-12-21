<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\PointSettingRequest;
use App\Http\Resources\CenterResource;

class PointSettingController extends ApiController
{
    public function update(PointSettingRequest $request)
    {
        $center = $this->getCurrentCenterOrFail()->load('tossKey');
        $isPointEnabled = $request->integer('is_point_enabled') === 1;

        if ($isPointEnabled && !$center->canEnablePoint()) {
            return $this->failed('회원앱 결제를 받는 센터만 포인트를 제공할 수 있습니다. 설정에서 토스페이먼츠 연동 키를 먼저 등록해주세요.');
        }

        $center->update(['is_point_enabled' => $isPointEnabled ? 1 : 0]);

        return $this->success(CenterResource::make($center));
    }
}
