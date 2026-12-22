<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\ExerciseRequest;
use App\Http\Resources\ExerciseResource;
use App\Models\Exercise;
use Illuminate\Database\Eloquent\Builder;

/*
 * 운동 라이브러리 관리. 센터마다 두지 않은 전체 공용 목록이라 관리자가 등록한다 (정해야할것 09-A).
 * 센터는 이 가운데 가진 운동을 보유 기구(center_exercises)로 고르고, 새로 등록한 운동은 어느 센터의 보유 기구에도 들어가지 않는다 (정해야할것 09-O).
 * 순서 위/아래는 공용 PATCH /api/admin/sequence 를 쓴다 (센터가 없어 전체 운동끼리 자리를 바꾼다)
 */
class ExerciseController extends ApiController
{
    public function index(ExerciseRequest $request)
    {
        $query = Exercise::query()->search($request->part, $request->word);

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (ExerciseRequest 의 order_by). 보내지 않으면 트레이너 운동추가 목록과 같은 순서다
        $this->sortByRequest($query, $request, fn (Builder $defaultQuery) => $defaultQuery->ordered());

        return ExerciseResource::collection($query->paginate($request->per_page ?? 10));
    }

    // 순서를 비우면 맨 뒤(최댓값 + 1)로 간다 (AutoOrder)
    public function store(ExerciseRequest $request)
    {
        $exercise = Exercise::query()->create([
            'name' => $request->name,
            'equipment' => $request->equipment,
            'part' => $request->part,
            'order' => $request->order,
        ]);

        return $this->success(ExerciseResource::make($exercise->refresh()));
    }

    public function show(Exercise $exercise)
    {
        return $this->success(ExerciseResource::make($exercise));
    }

    // 루틴에 쓰인 운동을 고치면 그 루틴에서도 바뀐 이름이 보인다
    public function update(ExerciseRequest $request, Exercise $exercise)
    {
        $exercise->update([
            'name' => $request->name,
            'equipment' => $request->equipment,
            'part' => $request->part,
            'order' => $request->order,
        ]);

        return $this->success(ExerciseResource::make($exercise->refresh()));
    }

    // soft delete. 트레이너앱 운동추가, 기구 라이브러리, 대표 웹 보유 기구 표에서만 빠지고, 이 운동을 쓴 루틴과 운동 기록에는 이름이 남는다 (exercise 관계가 withTrashed)
    public function destroy(ExerciseRequest $request)
    {
        Exercise::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
