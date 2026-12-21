<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\CenterUserRequest;
use App\Http\Resources\CenterUserResource;
use App\Models\CenterUser;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CenterUserController extends ApiController
{
    public function index(CenterUserRequest $request)
    {
        $query = CenterUser::query()
            ->with('center')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where(fn (Builder $wordQuery) => $this->whereMaskedNameOrContact($wordQuery, $request->word));
            })
            ->when($request->filled('started_at'), function (Builder $query) use ($request) {
                $query->where('joined_on', '>=', Carbon::parse($request->started_at)->toDateString());
            })
            ->when($request->filled('ended_at'), function (Builder $query) use ($request) {
                $query->where('joined_on', '<=', Carbon::parse($request->ended_at)->toDateString());
            });

        $this->sortByRequest($query, $request);

        return CenterUserResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(CenterUser $centerUser)
    {
        return $this->success(CenterUserResource::make($centerUser->load(['center', 'user'])));
    }

    public function update(CenterUserRequest $request, CenterUser $centerUser)
    {
        $centerUser->update(['joined_on' => $request->joined_on]);

        return $this->success(CenterUserResource::make($centerUser->refresh()->load(['center', 'user'])));
    }

    public function destroy(CenterUserRequest $request)
    {
        $rejectedMessage = DB::transaction(function () use ($request) {
            $centerUsers = CenterUser::query()->whereIn('id', $request->ids)->orderBy('id')->lockForUpdate()->get();

            if ($centerUsers->contains(fn (CenterUser $centerUser) => $centerUser->hasUnfinishedLesson())) {
                return CenterUser::UNFINISHED_LESSON_MESSAGE;
            }

            $centerUsers->each->delete();

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }
}
