<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

// 대표 웹 설정의 요금 결제 (이용요금 카드 등록, 결제 내역. 고객 답 12-14)
class SubscriptionRequest extends BaseFormRequest
{
    /*
     * 토스페이먼츠 카드 등록창이 돌려준 인증 키(한 번만 쓸 수 있다, 300자까지)와 등록을 시작할 때 넘긴 구매자 값.
     * 구매자 값으로 센터를 찾으므로 string 으로 숫자 JSON 을 막는다 (MySQL 은 숫자 0 을 글자로 시작하는 모든 값과 같다고 본다)
     */
    public function registerCard()
    {
        return [
            'auth_key' => ['required', 'string', 'max:300'],
            'customer_key' => ['required', 'string', 'max:50'],
            ...$this->getAgreedTermsRules(),
        ];
    }

    public function pay()
    {
        return $this->getAgreedTermsRules();
    }

    // 동의하는 계약 조건은 화면에서 본 것의 id 로 받는다. 그 사이 조건이 바뀌면 동의를 받지 않는다
    public function agreeContract()
    {
        return [
            'contract_id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function payments()
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }

    /*
     * 대표가 화면에서 보고 동의한 매월 결제 금액(부가세 포함)과 매월 결제일. 첫 결제와 이용 종료 뒤 다시 하는 결제에만 필요하다 (CenterSubscription::getNewBillingDay).
     * 동의했는지만 받으면 화면을 띄워둔 사이 금액이 바뀌거나 자정이 지나도 예전 조건에 한 동의로 결제된다
     */
    private function getAgreedTermsRules(): array
    {
        return [
            'agreed_amount' => ['nullable', 'integer', 'required_with:agreed_billing_day'],
            'agreed_billing_day' => ['nullable', 'integer', 'required_with:agreed_amount'],
        ];
    }

    // 동의한 결제 조건. 보내지 않았으면 null 이다
    public function getAgreedTerms(): ?array
    {
        return $this->filled('agreed_amount')
            ? ['amount' => (int) $this->agreed_amount, 'billing_day' => (int) $this->agreed_billing_day]
            : null;
    }
}
