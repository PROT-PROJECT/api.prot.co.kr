<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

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
