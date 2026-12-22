<?php

namespace App\Http\Requests\Owner;

use App\Enums\PaymentMethod;
use App\Http\Requests\BaseFormRequest;
use App\Models\Payment;
use Illuminate\Validation\Rule;

// 대표 결제 내역 (숫자 카드, PT 등록 내역 표, 결제 기록, 환불). 관리자는 PaymentRequest 를 쓴다
class PaymentRequest extends BaseFormRequest
{
    // 위 기간 버튼. 보내지 않으면 이번달 1일 ~ 오늘이다
    public function summary()
    {
        return self::periodRules();
    }

    // 표의 최근 7일 버튼과 페이지 번호
    public function index()
    {
        return [
            ...self::periodRules(),
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /*
     * 결제를 남기지 않은 PT 이용권(예약 수락으로 생긴 이용권)에 현장 결제 기록 남기기 (정해야할것 07-9). 금액은 이용권 가격이라 받지 않는다.
     * 이용권이 지금 센터 것인지, 결제가 이미 있는지는 컨트롤러가 잠근 이용권 행으로 본다
     */
    public function store()
    {
        return [
            'pt_ticket_id' => ['required', 'integer'],
            'method' => ['required', PaymentMethod::ruleIn()],
            'installment_months' => ['nullable', 'integer', Rule::in(Payment::INSTALLMENT_MONTHS)],
        ];
    }

    // 환불 금액은 대표가 넣는다. 결제 금액보다 큰지는 컨트롤러가 잠근 결제 행으로 확인한다 (정해야할것 10-B2)
    public function refund()
    {
        return [
            'refund_amount' => ['required', 'integer', 'min:1', 'max_digits:10'],
        ];
    }

    // 결제 시각(paid_at) 기준 날짜. 끝 날짜는 그날 23:59:59 까지다
    public static function periodRules(): array
    {
        return [
            'started_at' => ['nullable', 'date'],
            'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
