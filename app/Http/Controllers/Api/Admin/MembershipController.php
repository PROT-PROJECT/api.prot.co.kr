<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\MembershipRequest;
use App\Http\Resources\MembershipResource;
use App\Models\Membership;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class MembershipController extends ApiController
{
    public function index(MembershipRequest $request)
    {
        $query = Membership::query()
            ->with(['center', 'centerUser'])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('center_user_id'), function (Builder $query) use ($request) {
                $query->where('center_user_id', $request->center_user_id);
            })
            ->when($request->filled('started_at'), function (Builder $query) use ($request) {
                $query->where('ended_on', '>=', Carbon::parse($request->started_at)->toDateString());
            })
            ->when($request->filled('ended_at'), function (Builder $query) use ($request) {
                $query->where('ended_on', '<=', Carbon::parse($request->ended_at)->toDateString());
            });

        $this->sortByRequest($query, $request);

        return MembershipResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Membership $membership)
    {
        return $this->success(MembershipResource::make($membership->load(['center', 'centerUser'])));
    }

    public function update(MembershipRequest $request, Membership $membership)
    {
        $membership->update([
            'started_on' => $request->started_on,
            'ended_on' => $request->ended_on,
        ]);

        return $this->success(MembershipResource::make($membership->refresh()->load(['center', 'centerUser'])));
    }

    public function destroy(MembershipRequest $request)
    {
        Membership::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
