<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\ExerciseRequest;
use App\Http\Resources\ExerciseResource;
use App\Models\Exercise;
use Illuminate\Database\Eloquent\Builder;

class ExerciseController extends ApiController
{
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
