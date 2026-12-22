<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TrainerResource;
use App\Models\Center;

class CenterController extends ApiController
{
    /** 지금 센터 바꾸기 (소속센터 시트 저장하기, 홈 센터 전환). 퇴사 처리되지 않은 근무 센터 중에서 고른다. 휴직 중인 센터도 고를 수 있다
     */
    public function select(Center $center)
    {
        $trainer = auth()->user();

        if (!$center->isUsable()) {
            return $this->failed(Center::UNUSABLE_MESSAGE);
        }

        if (!$trainer->canUseCenter($center)) {
            return $this->failed('근무 중인 헬스장만 선택할 수 있습니다.');
        }

        $trainer->update(['center_id' => $center->id]);

        // 화면이 보낸 예전 센터 대신 고른 센터를 돌려줘 앱이 저장된 내 정보를 고른 센터로 바꾼다
        return $this->success(TrainerResource::make($trainer->ignoreRequestedCenter()->load('center')));
    }
}
