<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\CenterExerciseRequest;
use App\Models\Exercise;

// 대표 웹 설정 보유 기구 탭의 보유 스위치와 보유 기구로 추가, 보유 기구에서 제외 버튼. 지금 센터의 보유 기구에 운동을 넣고 뺀다 (정해야할것 09-A)
class CenterExerciseController extends ApiController
{
    // 관리자가 지운 운동이 하나라도 있으면 아무것도 넣지 않는다. 이미 있는 운동은 그대로 둔다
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

    // 보유 기구에서 뺀다. 그 운동을 쓰던 루틴, 수업일지는 그대로이고 트레이너앱 운동추가 목록에서만 빠진다 (기구 라이브러리에서 다시 가져올 수 있다)
    public function destroy(CenterExerciseRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $center->exercises()->detach(collect($request->exercise_ids)->map(fn ($exerciseId) => (int) $exerciseId));

        return $this->success();
    }
}
