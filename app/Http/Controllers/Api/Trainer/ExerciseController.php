<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\ExerciseRequest;
use App\Http\Resources\ExerciseResource;
use App\Models\Exercise;

class ExerciseController extends ApiController
{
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
