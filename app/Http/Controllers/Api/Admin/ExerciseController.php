<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\ExerciseRequest;
use App\Http\Resources\ExerciseResource;
use App\Models\Exercise;
use Illuminate\Database\Eloquent\Builder;

class ExerciseController extends ApiController
{
    public function index(ExerciseRequest $request)
    {
        $query = Exercise::query()->search($request->part, $request->word);

        $this->sortByRequest($query, $request, fn (Builder $defaultQuery) => $defaultQuery->ordered());

        return ExerciseResource::collection($query->paginate($request->per_page ?? 10));
    }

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

    public function destroy(ExerciseRequest $request)
    {
        Exercise::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
