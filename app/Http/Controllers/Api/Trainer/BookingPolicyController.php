<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\BookingPolicyRequest;
use App\Http\Resources\TrainerProfileResource;

/*
 * 트레이너앱 마이의 예약 변경·취소 설정 (Figma 수정본 997:20540). 지금 값은 내 프로필(GET /api/trainer/profile)의 trainer_profile 에 있다.
 * 확정된 수업(승인한 신청)에만 쓰인다. 끄면 회원이 그 트레이너의 확정된 수업을 바꾸거나 취소할 수 없다 (PtBooking::getRescheduleRejectedMessage, getCancelRejectedMessage)
 */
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
