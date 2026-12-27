<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MembershipPauseRequest extends FormRequest
{
    public function rules(): array
    {
        // 신청과 직접 등록은 오늘부터다
        return [
            'started_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'ended_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:started_on', 'before:+1 year'],
        ];
    }
}
