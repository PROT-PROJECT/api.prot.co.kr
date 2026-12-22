<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\ExerciseRequest;
use App\Http\Resources\ExerciseResource;
use App\Models\Exercise;

/*
 * 회원 일지 작성, 지난 수업 일지 작성의 운동추가 목록. 지금 센터의 보유 기구만 보인다 (정해야할것 09-A).
 * 없는 운동은 기구 라이브러리(LibraryExerciseController)에서 골라 보유 기구에 더한다 (CenterExerciseController)
 */
class ExerciseController extends ApiController
{
    // 부위 칩, 기구와 운동명 검색 (Exercise::scopeSearch). 관리자가 정한 순서다
    public function index(ExerciseRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $exercises = Exercise::query()
            ->inCenter($center)
            ->search($request->part, $request->word)
            ->ordered()
            ->paginate($request->per_page ?? 10);

        return ExerciseResource::collection($exercises);
    }
}
