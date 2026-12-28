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
            // 기존 이용권에도 적용하려면 회원 동의를 요청한다
            'asks_existing' => ['nullable', 'boolean'],
            'change_reason' => ['required_if_accepted:asks_existing', 'nullable', 'string', 'max:200'],
        ];
    }

    public function attributes(): array
    {
        return [
            'booking_cancel_policy' => '취소 기준',
            'booking_cancel_hours' => '취소 마감 시간',
            'change_reason' => '변경 사유',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
