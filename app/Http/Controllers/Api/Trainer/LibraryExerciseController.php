<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\ExerciseRequest;
use App\Http\Resources\ExerciseResource;
use App\Models\Exercise;

/*
 * 기구 라이브러리 (운동추가, 회원 일지 작성의 + 기구 라이브러리에서 추가). 관리자가 등록한 운동 전체에 지금 센터의 보유 여부(is_owned)를 붙인다 (정해야할것 09-A).
 * 보유한 운동도 보여서 트레이너가 찾는 운동이 이미 보유 기구에 있는지 알 수 있다 (사용자 지시 12-14. 누르면 앱이 보유 중이라고 알린다).
 * 고른 운동은 CenterExerciseController 가 보유 기구에 더해 운동추가 목록에 보인다
 */
class LibraryExerciseController extends ApiController
{
    // 부위 칩, 기구와 운동명 검색은 운동추가 목록과 같다 (Trainer\ExerciseRequest).
    // 가져올 수 있는 운동(보유하지 않은 운동)을 먼저, 보유한 운동을 뒤에 두고 그 안은 관리자가 정한 순서다
    public function index(ExerciseRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $exercises = Exercise::query()
            ->withIsOwned($center)
            ->search($request->part, $request->word)
            ->orderBy('is_owned')
            ->ordered()
            ->paginate($request->per_page ?? 10);

        return ExerciseResource::collection($exercises);
    }
}
