<?php

namespace App\Http\Requests;

use App\Enums\PtProductType;
use App\Http\Requests\Trainer\PtProductRequest as TrainerPtProductRequest;

// 관리자 PT 상품. 트레이너는 Trainer\PtProductRequest, 대표는 Owner\PtProductRequest 를 쓴다 (07 이 회원 분기를 더한다)
class PtProductRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'trainer_id' => ['nullable', 'integer'],
                'type' => ['nullable', PtProductType::ruleIn()],
                'is_visible' => ['nullable', 'boolean'],
                'word' => ['nullable', 'string', 'max:500'],
                'order_by' => ['nullable', 'in:id,order,price'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    // 센터, 담당 트레이너, 종류는 받지 않는다 (종류는 판매 가격으로 다시 정한다)
    public function update()
    {
        if ($this->isAdmin) {
            return [
                ...TrainerPtProductRequest::productRules(),
                'is_visible' => ['required', 'boolean'],
            ];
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

    public function rules(): array
    {
        return parent::rules();
    }
}
