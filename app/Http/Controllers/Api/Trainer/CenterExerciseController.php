<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\CenterExerciseRequest;
use App\Models\Exercise;

// 기구 라이브러리에서 고른 운동을 지금 센터의 보유 기구에 더한다. 그 센터 트레이너가 모두 같이 쓰는 목록이고 대표 웹 보유 기구 탭에도 보유로 보인다 (정해야할것 09-A)
class CenterExerciseController extends ApiController
{
    // 관리자가 지운 운동이 하나라도 있으면 아무것도 더하지 않는다. 이미 있는 운동은 그대로 둔다
    public function store(CenterExerciseRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $exerciseIds = collect($request->exercise_ids);

        if (!Exercise::existsAll($exerciseIds)) {
            return $this->failed(Exercise::MISSING_MESSAGE);
        }

        $center->addExercises($exerciseIds);

        return $this->success();
    }
}
