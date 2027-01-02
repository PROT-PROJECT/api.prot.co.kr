<?php

namespace App\Http\Requests;

class CenterUserRequest extends BaseFormRequest
{
    // 관리자 명부 목록. 가입일(joined_on) 기간과 목록 헤더 클릭 정렬
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'word' => ['nullable', 'string', 'max:50'],
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,name,joined_on'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    // 회원이 고른 센터 (가입의 센터 선택, 헬스장 변경). 처음 연결하는 센터는 개인정보 제공 동의(agrees.third_party)가 있어야 하고, 이미 이어진 센터로 바꿀 때는 받지 않아 컨트롤러가 확인한다
    public function store()
    {
        return [
            'center_id' => ['required', 'integer'],
            'agrees.third_party' => ['nullable', 'boolean'],
        ];
    }

    public function update()
    {
        if ($this->isAdmin) {
            return [
                'joined_on' => ['required', 'date_format:Y-m-d'],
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
