<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\PointRequest;
use App\Http\Resources\PointHistoryResource;
use App\Http\Resources\PointSummaryResource;
use App\Models\PointHistory;
use App\Services\PointWallet;

class PointController extends ApiController
{
    public function show()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        return $this->success(PointSummaryResource::make([
            'center' => $centerUser->center,
            'wallet' => new PointWallet($centerUser->user_id, $centerUser->center_id),
        ]));
    }

    public function histories(PointRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $histories = PointHistory::query()
            ->with('userCoupon')
            ->whereOwnedBy($centerUser->user_id, $centerUser->center_id)
            ->latest('id')
            ->paginate($request->per_page ?? 20);

        return PointHistoryResource::collection($histories);
    }
}
