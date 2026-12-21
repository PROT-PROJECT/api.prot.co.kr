<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\RoutineRequest;
use App\Http\Resources\RoutineResource;
use App\Models\Routine;

class RoutineController extends ApiController
{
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
