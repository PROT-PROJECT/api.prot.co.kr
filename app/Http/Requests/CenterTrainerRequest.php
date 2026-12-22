<?php

namespace App\Http\Requests;

use App\Enums\CenterTrainerStatus;

// 관리자 트레이너 소속. 트레이너 근무 센터는 Trainer\CenterTrainerRequest 를 쓴다
class CenterTrainerRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'status' => ['nullable', CenterTrainerStatus::ruleIn()],
                'order_by' => ['nullable', 'in:id,joined_on'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    public function update()
    {
        if ($this->isAdmin) {
            return [
                'status' => ['required', CenterTrainerStatus::ruleIn()],
                'joined_on' => ['required', 'date'],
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

    // 트레이너 소속의 joined_on 은 입사일이다 (공용 칸 이름은 명부의 가입일)
    public function attributes(): array
    {
        return ['joined_on' => '입사일'];
    }
}
