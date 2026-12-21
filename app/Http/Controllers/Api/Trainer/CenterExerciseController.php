<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\CenterExerciseRequest;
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
}
