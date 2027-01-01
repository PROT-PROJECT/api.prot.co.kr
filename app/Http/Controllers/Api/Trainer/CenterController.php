<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TrainerResource;
use App\Models\Center;
use App\Models\Trainer;
use Illuminate\Support\Facades\DB;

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

        // 동의 철회(퇴사)와 겹쳐 떠난 센터가 지금 센터로 다시 저장되지 않게 계정 행을 잡고 확인한다
        $isSelected = DB::transaction(function () use ($trainer, $center) {
            Trainer::query()->lockForUpdate()->findOrFail($trainer->id);

            if (!$trainer->canUseCenter($center)) {
                return false;
            }

            $trainer->update(['center_id' => $center->id]);

            return true;
        });

        if (!$isSelected) {
            return $this->failed('근무 중인 헬스장만 선택할 수 있습니다.');
        }

        // 화면이 보낸 예전 센터 대신 고른 센터를 돌려줘 앱이 저장된 내 정보를 고른 센터로 바꾼다
        return $this->success(TrainerResource::make($trainer->ignoreRequestedCenter()->load('center')));
    }
}
