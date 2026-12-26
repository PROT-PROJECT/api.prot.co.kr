<?php

namespace App\Http\Requests\Owner;

use App\Enums\PaymentMethod;
use App\Enums\UserStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\Payment;
use Illuminate\Validation\Rule;

// 대표 웹 회원 관리 (회원 표, 회원 추가, 수정 모달, 일괄 연동). 관리자 명부는 CenterUserRequest 를 쓴다
class CenterUserRequest extends BaseFormRequest
{
    // 대표 기준 상태 탭(휴면 있음, 신규 없음)과 이름 검색. 정렬(가입일)은 고르는 목록이 없어 받지 않는다
    public function index()
    {
        return [
            'status' => ['nullable', Rule::in(UserStatus::getOwnerValues())],
            'word' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [...self::userRules(), ...self::registrationRules()];
    }

    public function update()
    {
        return [...self::userRules(), ...self::registrationRules()];
    }

    // 현장 결제 등록 (결제 내역). PT 상품만, 담당 트레이너는 상품의 트레이너다
    public function sellPt()
    {
        return [
            'pt_product_id' => ['required', 'integer'],
            'seller_trainer_id' => ['required', 'integer'],
            'method' => ['required', PaymentMethod::ruleIn()],
            'installment_months' => ['nullable', 'integer', Rule::in(Payment::INSTALLMENT_MONTHS)],
        ];
    }

    // 고른 행 id. 지금 센터 행인지와 앱과 이어졌는지는 컨트롤러가 본다
    public function requestLink()
    {
        return [
            'ids' => ['required', 'array'],
            'ids.*' => ['required', 'integer'],
        ];
    }

    /*
     * 이름, 연락처(ContactInput 이 하이픈을 빼고 보낸다), 이메일, 가입일. 가입일 칸(연, 월, 일)은 프론트가 Y-m-d 로 합쳐 보내고 필수 표시가 없어 비울 수 있다.
     * 관리자 명부 수정도 같은 칸 규칙을 쓴다
     */
    public static function userRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'contact' => ['required', 'string', 'regex:/^\d{10,11}$/'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'joined_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    // 회원권 종류, PT 종류, 담당 트레이너(trainers id), 결제 방식, 할부. 상품과 트레이너가 지금 센터 것인지, 결제 방식이 있어야 하는지는 컨트롤러가 본다. 금액은 받지 않는다
    public static function registrationRules(): array
    {
        return [
            'membership_product_id' => ['nullable', 'integer'],
            'pt_product_id' => ['nullable', 'integer'],
            'trainer_id' => ['nullable', 'integer'],
            'method' => ['nullable', PaymentMethod::ruleIn()],
            'installment_months' => ['nullable', 'integer', Rule::in(Payment::INSTALLMENT_MONTHS)],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
