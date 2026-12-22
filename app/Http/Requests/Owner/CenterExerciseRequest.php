<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

// 대표 웹 보유 기구 탭에서 지금 센터 보유 기구에 운동 넣기, 빼기. 넣을 운동이 있는지는 컨트롤러가 본다 (Exercise::existsAll)
class CenterExerciseRequest extends BaseFormRequest
{
    public function store()
    {
        return self::exerciseIdsRules();
    }

    public function destroy()
    {
        return self::exerciseIdsRules();
    }

    private static function exerciseIdsRules(): array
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
