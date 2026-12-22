<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\RoutineRequest;
use App\Http\Resources\RoutineResource;
use App\Models\Routine;

// 회원 루틴확인 (트레이너가 작성한 루틴 카드)
class RoutineController extends ApiController
{
    /** 지금 센터 명부 행에 작성된 저장한 루틴. 작성한 트레이너는 가리지 않는다 (정해야할것 09-F)
     */
    public function index(RoutineRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $routines = Routine::query()
            ->where('center_user_id', $centerUser->id)
            ->saved()
            ->withCardValues()
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return RoutineResource::collection($routines);
    }
}
