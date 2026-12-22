<?php

namespace App\Http\Requests;

// 회원 트레이너 시간표와 예약 일정의 시간 칸. 트레이너는 Trainer\AvailabilityRequest 를 쓴다 (가능시간은 관리자 API 가 없다)
class AvailabilityRequest extends BaseFormRequest
{
    // 그 날짜가 든 주(월 ~ 일). 보내지 않으면 이번 주다
    public function index()
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    // 고른 상품 또는 이용권 하나의 1회 시간으로 시작 시각을 만든다
    public function slots()
    {
        return PtBookingRequest::productOrTicketRules();
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
