<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TrainerResource;
use App\Models\Center;

class CenterController extends ApiController
{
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

        return $this->success(TrainerResource::make($trainer->ignoreRequestedCenter()->load('center')));
    }
}
