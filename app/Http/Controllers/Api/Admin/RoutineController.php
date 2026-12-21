<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\RoutineRequest;
use App\Http\Resources\RoutineResource;
use App\Models\Routine;
use Illuminate\Database\Eloquent\Builder;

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

        $this->sortByRequest($query, $request);

        return RoutineResource::collection($query->paginate($request->per_page ?? 10));
    }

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

        return $this->success(RoutineResource::make($routine->refresh()->loadDetail()));
    }

    public function destroy(RoutineRequest $request)
    {
        Routine::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
