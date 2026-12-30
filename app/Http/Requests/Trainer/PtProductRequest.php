<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

// 트레이너 PT 상품관리 (상품 카드, 상품등록과 상품수정 모달). 대표는 Owner\PtProductRequest, 관리자는 PtProductRequest 를 쓴다
class PtProductRequest extends BaseFormRequest
{
    // 종류(type)는 받지 않고 판매 가격으로 정한다. 센터, 담당 트레이너는 로그인한 트레이너의 지금 센터와 본인이다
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

    // 레슨 횟수, 1회당 시간, 유효 기간은 숫자 3자리 (대표 웹 모달 countMaxLength), 판매 가격은 숫자 10자리. 관리자 수정도 같이 쓴다
    public static function productRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'subtitle' => ['nullable', 'string', 'max:50'],
            'lesson_count' => ['required', 'integer', 'min:1', 'max:999'],
            'lesson_minutes' => ['required', 'integer', 'min:1', 'max:999'],
            'price' => ['required', 'integer', 'min:0', 'max_digits:10'],
            'valid_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'valid_months' => ['required_without:valid_days', 'nullable', 'integer', 'min:1', 'max:999'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
