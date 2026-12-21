<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\BookingPolicyRequest;
use App\Http\Resources\TrainerProfileResource;

class BookingPolicyController extends ApiController
{
    public function update(BookingPolicyRequest $request)
    {
        $trainerProfile = auth()->user()->trainerProfile;

        $trainerProfile->update([
            'allows_booking_reschedule' => $request->boolean('allows_booking_reschedule'),
        ]);

        return $this->success(TrainerProfileResource::make($trainerProfile));
    }
}
