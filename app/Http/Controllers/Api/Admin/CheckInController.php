<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\CheckInRequest;
use App\Http\Resources\CheckInResource;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class CheckInController extends ApiController
{
    public function index(CheckInRequest $request)
    {
        $query = CheckIn::query()
            ->with('centerUser')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('center_user_id'), function (Builder $query) use ($request) {
                $query->where('center_user_id', $request->center_user_id);
            })
            ->when($request->filled('started_at'), function (Builder $query) use ($request) {
                $query->where('checked_in_on', '>=', Carbon::parse($request->started_at)->toDateString());
            })
            ->when($request->filled('ended_at'), function (Builder $query) use ($request) {
                $query->where('checked_in_on', '<=', Carbon::parse($request->ended_at)->toDateString());
            });

        $this->sortByRequest($query, $request);

        return CheckInResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(CheckIn $checkIn)
    {
        return $this->success(CheckInResource::make($checkIn->load('centerUser')));
    }

    public function update(CheckInRequest $request, CheckIn $checkIn)
    {
        $checkedInAt = Carbon::parse($request->checked_in_at);
        $checkedOutAt = $request->filled('checked_out_at') ? Carbon::parse($request->checked_out_at) : null;
        $isCheckOutKept = $checkedOutAt !== null
            && $checkIn->checked_out_at !== null
            && $checkedOutAt->format('Y-m-d H:i') === Carbon::parse($checkIn->checked_out_at)->format('Y-m-d H:i');

        $isDuplicated = CheckIn::query()
            ->where('center_user_id', $checkIn->center_user_id)
            ->where('checked_in_on', $checkedInAt->toDateString())
            ->whereKeyNot($checkIn->id)
            ->exists();

        if ($isDuplicated) {
            return $this->failed('그날 출석 기록이 이미 있습니다.');
        }

        $checkIn->update([
            'checked_in_at' => $checkedInAt->format('Y-m-d H:i:s'),
            'checked_out_at' => $checkedOutAt?->format('Y-m-d H:i:s'),
            'is_auto_checked_out' => $isCheckOutKept && $checkIn->isAutoCheckedOut() ? 1 : 0,
            'checked_in_on' => $checkedInAt->toDateString(),
        ]);

        $checkIn->centerUser->user->refreshGrowth();

        return $this->success(CheckInResource::make($checkIn->refresh()->load('centerUser')));
    }

    public function destroy(CheckInRequest $request)
    {
        $userIds = CenterUser::withTrashed()
            ->whereIn('id', CheckIn::query()->whereIn('id', $request->ids)->select('center_user_id'))
            ->pluck('user_id')
            ->unique();

        CheckIn::query()->whereIn('id', $request->ids)->delete();

        User::withTrashed()->whereIn('id', $userIds)->get()->each(fn (User $user) => $user->refreshGrowth());

        return $this->success();
    }
}
