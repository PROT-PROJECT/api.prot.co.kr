<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\RoutineRequest;
use App\Http\Resources\RoutineResource;
use App\Models\Routine;
use Illuminate\Database\Eloquent\Builder;

/*
 * 회원 루틴(회원 일지) 관리. 루틴은 트레이너가 만들어 등록이 없고, 관리자는 일지 정보만 고친다 (운동과 세트는 트레이너 화면에서 고친다).
 * 공용 PATCH /api/admin/update 는 루틴을 고치지 못한다 (임시저장 여부, 받는 회원, 작성한 트레이너는 서버가 정한 값이다)
 */
class RoutineController extends ApiController
{
    public function index(RoutineRequest $request)
    {
        $query = Routine::query()
            ->withCount('routineExercises')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('trainer_id'), function (Builder $query) use ($request) {
                $query->where('trainer_id', $request->trainer_id);
            })
            ->when($request->filled('center_user_id'), function (Builder $query) use ($request) {
                $query->where('center_user_id', $request->center_user_id);
            })
            ->when($request->filled('body_part'), function (Builder $query) use ($request) {
                $query->where('body_part', $request->body_part);
            })
            ->when($request->filled('difficulty'), function (Builder $query) use ($request) {
                $query->where('difficulty', $request->difficulty);
            })
            ->when($request->filled('is_draft'), function (Builder $query) use ($request) {
                $query->where('is_draft', $request->boolean('is_draft') ? 1 : 0);
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where('title', 'like', '%' . $request->word . '%');
            })
            ->whereWithinDays('created_at', $request->started_at, $request->ended_at);

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (RoutineRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return RoutineResource::collection($query->paginate($request->per_page ?? 10));
    }

    // 트레이너 상세와 같이 운동, 세트까지 싣는다
    public function show(Routine $routine)
    {
        return $this->success(RoutineResource::make($routine->loadDetail()));
    }

    public function update(RoutineRequest $request, Routine $routine)
    {
        $routine->update([
            'title' => $request->title,
            'body_part' => $request->body_part,
            'difficulty' => $request->difficulty,
            'target_minutes' => $request->target_minutes,
        ]);

        // 요청에서 글자로 온 숫자("45")가 응답에 그대로 나가지 않게 저장한 값을 다시 읽는다
        return $this->success(RoutineResource::make($routine->refresh()->loadDetail()));
    }

    // soft delete. 회원, 트레이너 목록에서 빠지고, 이 루틴으로 남긴 운동 기록에서는 제목이 보인다 (routine 관계가 withTrashed)
    public function destroy(RoutineRequest $request)
    {
        Routine::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
