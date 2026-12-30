<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

// 대표 설정 헬스장 상품의 PT 상품 추가, 수정 모달. 보조문구, 1회당 시간, 노출 칸이 없어 받지 않는다
class PtProductRequest extends BaseFormRequest
{
    public function store()
    {
        return self::productRules();
    }

    public function update()
    {
        return self::productRules();
    }

    // 담당 트레이너가 이 헬스장 트레이너인지는 컨트롤러가 확인한다
    public static function productRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'lesson_count' => ['required', 'integer', 'min:1', 'max:999'],
            'price' => ['required', 'integer', 'min:0', 'max_digits:10'],
            'valid_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'valid_months' => ['required_without:valid_days', 'nullable', 'integer', 'min:1', 'max:999'],
            'trainer_id' => ['required', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
