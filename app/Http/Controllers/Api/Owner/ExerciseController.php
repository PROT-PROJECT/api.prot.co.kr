<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\ExerciseRequest;
use App\Http\Resources\ExerciseResource;
use App\Models\Exercise;
use Illuminate\Database\Eloquent\Builder;

/*
 * 대표 웹 설정 보유 기구 탭의 운동 표. 관리자가 등록한 운동 라이브러리 전체에 지금 센터의 보유 여부(is_owned)를 붙인다 (정해야할것 09-A).
 * 보유 기구는 트레이너앱 운동추가에 보이는 운동이고, 넣고 빼기는 CenterExerciseController 다
 */
class ExerciseController extends ApiController
{
    /** 전체, 보유, 미보유 탭(ownership)과 부위, 기구와 운동명 검색. 관리자가 정한 순서다.
     *  counts 는 부위와 검색어만 건 탭 숫자다 (total 전체, owned 보유. 미보유는 둘의 차)
     */
    public function index(ExerciseRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $searchQuery = fn () => Exercise::query()->search($request->part, $request->word);

        $exercises = $searchQuery()
            ->withIsOwned($center)
            ->when($request->ownership === Exercise::OWNERSHIP_OWNED, fn (Builder $query) => $query->inCenter($center))
            ->when($request->ownership === Exercise::OWNERSHIP_NOT_OWNED, fn (Builder $query) => $query->notInCenter($center))
            ->ordered()
            ->paginate($request->per_page ?? 10);

        return ExerciseResource::collection($exercises)->additional(['counts' => [
            'total' => $searchQuery()->count(),
            'owned' => $searchQuery()->inCenter($center)->count(),
        ]]);
    }
}
