<?php

namespace App\Http\Requests\Owner;

use App\Enums\PtCancelPolicy;
use App\Http\Requests\BaseFormRequest;
use App\Models\Center;
use Illuminate\Validation\Rule;

class BookingCancelPolicyRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'booking_cancel_policy' => ['required', 'string', PtCancelPolicy::ruleIn()],
            'booking_cancel_hours' => [
                Rule::requiredIf(fn () => $this->booking_cancel_policy === PtCancelPolicy::HOURS_BEFORE),
                'nullable',
                'integer',
                Rule::in(Center::BOOKING_CANCEL_HOURS_OPTIONS),
            ],
            'is_booking_restorable' => ['nullable', 'boolean'],
            'lesson_confirm_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'effective_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    public function attributes(): array
    {
        return [
            'booking_cancel_policy' => '취소 기준',
            'booking_cancel_hours' => '취소 마감 시간',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
