<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

// 기구 라이브러리에서 고른 운동을 지금 센터 보유 기구에 더하기. 운동이 있는지는 컨트롤러가 본다 (Exercise::existsAll)
class CenterExerciseRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'exercise_ids' => ['required', 'array'],
            'exercise_ids.*' => ['required', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
