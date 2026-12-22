<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Models\RoutineSet;

// 수업 진행 중의 세트 완료 (입력 카드의 실제 수행한 무게와 횟수)
class LessonJournalSetRequest extends BaseFormRequest
{
    // 무게는 루틴 세트, 회원 운동 기록과 같이 소수 첫째 자리까지 받는다 (정해야할것 09-D)
    public function store()
    {
        return [
            'routine_set_id' => ['required', 'integer'],
            'weight' => ['required', 'numeric', 'decimal:0,1', 'min:0', 'max:' . RoutineSet::MAX_WEIGHT],
            'reps' => ['required', 'integer', 'min:0', 'max:' . RoutineSet::MAX_REPS],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
