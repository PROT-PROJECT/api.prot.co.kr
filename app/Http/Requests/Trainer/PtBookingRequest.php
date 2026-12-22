<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

// 트레이너 PT 예약 신청 목록 (응답 대기, 응답 완료)과 요청 상세 수락, 반려. 회원, 관리자는 PtBookingRequest 를 쓴다
class PtBookingRequest extends BaseFormRequest
{
    // 응답 대기(0)와 응답 완료(1)를 따로 부른다 (각각 무한스크롤)
    public function index()
    {
        return [
            'is_responded' => ['required', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
