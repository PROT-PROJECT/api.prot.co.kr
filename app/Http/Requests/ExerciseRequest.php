<?php

namespace App\Http\Requests;

use App\Enums\BodyPart;

// 관리자 운동 라이브러리. 트레이너 운동추가 목록은 Trainer\ExerciseRequest 를 쓴다
class ExerciseRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'part' => ['nullable', BodyPart::ruleIn()],
                'word' => ['nullable', 'string', 'max:500'],
                'order_by' => ['nullable', 'in:id,name,order'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    // 순서를 비우면 맨 뒤(최댓값 + 1)로 간다 (AutoOrder)
    public function store()
    {
        if ($this->isAdmin) {
            return [
                'name' => ['required', 'string', 'max:50'],
                'equipment' => ['nullable', 'string', 'max:50'],
                'part' => ['required', BodyPart::ruleIn()],
                'order' => ['nullable', 'integer', 'min:0'],
            ];
        }

        return [];
    }

    public function update()
    {
        return $this->store();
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
