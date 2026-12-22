<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

// 트레이너앱 마이의 예약 변경·취소 설정 (확정된 수업의 예약 시간 변경 허용, 예약 취소 허용)
class BookingPolicyRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'allows_booking_reschedule' => ['required', 'boolean'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
