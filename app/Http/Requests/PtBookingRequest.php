<?php

namespace App\Http\Requests;

use App\Enums\PtBookingStatus;
use App\Enums\PtCancelPolicy;
use App\Enums\PtPurpose;
use App\Utils\Regex;

// 회원 예약 옵션, 신청내역, 예약 신청과 관리자 예약 신청 (isAdmin 분기). 트레이너는 Trainer\PtBookingRequest 를 쓴다
class PtBookingRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'trainer_id' => ['nullable', 'integer'],
                'center_user_id' => ['nullable', 'integer'],
                'status' => ['nullable', PtBookingStatus::ruleIn()],
                // 예약 시각(scheduled_started_at) 기준 날짜. 끝 날짜는 그날 23:59:59 까지다
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,scheduled_started_at,created_at,responded_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /*
     * 센터, 명부 행, 상태는 받지 않는다 (서버가 지금 센터와 PENDING 으로 정한다). 상품명, 1회 시간도 고른 상품, 이용권 값이다.
     * 요청 사항은 화면 입력 이름 request 가 Laravel $request->request 와 부딪혀 description 으로 받는다
     */
    public function store()
    {
        return [
            'trainer_id' => ['required', 'integer'],
            ...self::productOrTicketRules(),
            ...self::scheduleRules(),
            ...self::purposeRules(),
            ...self::cancelPolicyRules(),
        ];
    }

    // 결제 주문. 결제 상품(NORMAL, 가격 있음)만 주문한다. 이용권은 결제가 없어 받지 않는다 (사용자 지시 11-30)
    public function storeOrder()
    {
        return [
            'trainer_id' => ['required', 'integer'],
            'pt_product_id' => ['required', 'integer'],
            'pt_ticket_id' => ['prohibited'],
            'user_coupon_id' => ['nullable', 'integer'],
            ...self::scheduleRules(),
            ...self::purposeRules(),
            ...self::cancelPolicyRules(),
        ];
    }

    /*
     * 결제 승인. 토스페이먼츠 결제창이 successUrl 에 붙여 돌려준 결제 키, 주문번호, 금액이다.
     * 주문번호와 결제 키는 조회 값이라 string 으로 받는다 (숫자 0 이 다른 주문과 같다고 비교되지 않게)
     */
    public function confirmOrder()
    {
        return [
            'payment_key' => ['required', 'string', 'max:200'],
            'order_id' => ['required', 'string', 'max:64'],
            'amount' => ['required', 'integer', 'min:1'],
        ];
    }

    // 예약 변경은 새 날짜와 시작 시각만 받는다. 상품, 1회 시간, 트레이너는 신청 그대로다 (07 예약 변경)
    public function reschedule()
    {
        return self::scheduleRules();
    }

    // 예약 일정의 날짜 칸(Y-m-d)과 시간 칸('HH:MM'). 신청과 예약 변경이 같은 칸 이름을 쓴다
    public static function scheduleRules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'string', 'regex:' . Regex::HOUR_MINUTE],
        ];
    }

    public static function cancelPolicyRules(): array
    {
        return [
            'cancel_policy' => ['required', 'string', PtCancelPolicy::ruleIn()],
            'cancel_hours' => ['nullable', 'integer'],
        ];
    }

    public function update()
    {
        if ($this->isAdmin) {
            return self::purposeRules();
        }

        return [];
    }

    public function destroy()
    {
        if ($this->isAdmin) {
            return [
                'ids' => ['required', 'array'],
                'ids.*' => ['required', 'integer'],
            ];
        }

        return [];
    }

    // 상품(트레이너 등록 상품, PT 결제 묶음)과 이용권(다회권 보유 묶음) 가운데 하나 (예약 신청, 예약 일정 시간 칸)
    public static function productOrTicketRules(): array
    {
        return [
            'pt_product_id' => ['nullable', 'integer', 'required_without:pt_ticket_id', 'prohibits:pt_ticket_id'],
            'pt_ticket_id' => ['nullable', 'integer', 'required_without:pt_product_id'],
        ];
    }

    // 운동 목적은 여러 개 고른다 (정해야할것 07-8). 요청 사항은 ScheduleRequestInput REQUEST_MAX_LENGTH 200자
    public static function purposeRules(): array
    {
        return [
            'purposes' => ['nullable', 'array', 'max:' . count(PtPurpose::getValues())],
            'purposes.*' => ['required', PtPurpose::ruleIn(), 'distinct'],
            'description' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
