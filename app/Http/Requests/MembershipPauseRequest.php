<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MembershipPauseRequest extends FormRequest
{
    public function rules(): array
    {
        // 신청은 오늘부터다. 대표만 사유를 남기고 지난 날짜로 등록(소급)할 수 있다
        $isOwner = $this->is('api/owner/*');
        $isRetro = $isOwner && $this->started_on < today()->toDateString();

        return [
            'started_on' => ['required', 'date_format:Y-m-d', ...($isOwner ? ['after:-1 year'] : ['after_or_equal:today'])],
            'retro_reason' => [$isRetro && $this->isMethod('post') ? 'required' : 'nullable', 'string', 'max:200'],
            'ended_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:started_on', 'before:+1 year'],
        ];
    }

    public function attributes(): array
    {
        return [
            'started_on' => '휴회 시작일',
            'ended_on' => '휴회 종료일',
            'retro_reason' => '소급 사유',
        ];
    }
}
