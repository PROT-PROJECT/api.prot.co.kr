<?php

namespace App\Http\Requests;

// 관리자 회원권 관리. 회원권은 대표 회원 등록(11)이 만들어 등록이 없다
class MembershipRequest extends BaseFormRequest
{
    // 종료일(ended_on) 기간과 목록 헤더 클릭 정렬
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'center_user_id' => ['nullable', 'integer'],
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,started_on,ended_on'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    // 기간만 고친다. 이름, 가격, 결제는 산 때의 값이라 바꾸지 않는다
    public function update()
    {
        if ($this->isAdmin) {
            return [
                'started_on' => ['required', 'date_format:Y-m-d'],
                'ended_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:started_on'],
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
