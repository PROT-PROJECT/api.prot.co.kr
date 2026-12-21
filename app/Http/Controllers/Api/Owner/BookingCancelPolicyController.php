<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\PtCancelPolicy;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\BookingCancelPolicyRequest;
use App\Http\Resources\CenterResource;

class BookingCancelPolicyController extends ApiController
{
    public function update(BookingCancelPolicyRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $isHoursBefore = $request->booking_cancel_policy === PtCancelPolicy::HOURS_BEFORE;

        $center->update([
            'booking_cancel_policy' => $request->booking_cancel_policy,
            'booking_cancel_hours' => $isHoursBefore ? $request->integer('booking_cancel_hours') : null,
        ]);

        return $this->success(CenterResource::make($center));
    }
}
