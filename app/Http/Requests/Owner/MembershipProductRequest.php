<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

// 대표 설정 헬스장 상품의 회원권 상품. 관리자는 MembershipProductRequest 를 쓴다
class MembershipProductRequest extends BaseFormRequest
{
    // 회원권 추가, 수정 모달. 판매 가격은 숫자 10자리까지 받는다 (OwnerPriceInput priceMaxLength 10)
    public function store()
    {
        return self::productRules();
    }

    public function update()
    {
        return self::productRules();
    }

    // 스위치를 누를 때마다 뒤집지 않고 바뀐 값을 받아 두 번 눌려도 결과가 같다
    public function visibility()
    {
        return [
            'is_visible' => ['required', 'boolean'],
        ];
    }

    // 상품명, 이용 기간(개월, 숫자 3자리), 판매 가격. 관리자 수정도 같이 쓴다
    public static function productRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'months' => ['required', 'integer', 'min:1', 'max:999'],
            'price' => ['required', 'integer', 'min:0', 'max:9999999999'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
