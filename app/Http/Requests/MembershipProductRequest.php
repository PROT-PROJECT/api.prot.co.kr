<?php

namespace App\Http\Requests;

use App\Http\Requests\Owner\MembershipProductRequest as OwnerMembershipProductRequest;

// 관리자 회원권 상품. 대표 설정 헬스장 상품은 Owner\MembershipProductRequest 를 쓴다
class MembershipProductRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'word' => ['nullable', 'string', 'max:500'],
                'is_visible' => ['nullable', 'boolean'],
                'order_by' => ['nullable', 'in:id,order,price'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    // 센터는 바꾸지 않는다
    public function update()
    {
        if ($this->isAdmin) {
            return [
                ...OwnerMembershipProductRequest::productRules(),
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
