<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\CenterExerciseRequest;
use App\Models\Exercise;

class CenterExerciseController extends ApiController
{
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

    public function destroy(CenterExerciseRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $center->exercises()->detach(collect($request->exercise_ids)->map(fn ($exerciseId) => (int) $exerciseId));

        return $this->success();
    }
}
