<?php

namespace App\Http\Requests;

use App\Enums\WorkoutType;

// 회원 운동 시작(루틴 없이 시작하는 홈 [운동 시작]과 루틴 시작)과 운동 기록 저장
class WorkoutRequest extends BaseFormRequest
{
    // 루틴을 비우면 루틴 없이 운동 시간만 재기 시작한다 (홈 [운동 시작])
    public function store()
    {
        return [
            'routine_id' => ['nullable', 'integer'],
        ];
    }

    // 오늘 한 운동 부위, 유형. 하나 이상 고른다 (Figma 운동 기록 '운동 부위나 유형을 한 가지 이상 선택해 주세요.')
    public function record()
    {
        return [
            'types' => ['required', 'array', 'min:1', 'max:' . count(WorkoutType::getValues())],
            'types.*' => ['required', WorkoutType::ruleIn(), 'distinct'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
