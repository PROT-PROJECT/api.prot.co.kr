<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Models\RoutineSet;

// 지난 수업 일지 작성의 운동 추가 (운동추가에서 고른 운동과 세트 설정의 세트별 무게, 횟수)
class LessonJournalExerciseRequest extends BaseFormRequest
{
    // 운동 하나는 한 번만 고르고(운동추가 카드), 세트가 없는 운동은 받지 않는다. 무게와 횟수 범위는 수업 진행 중 세트 완료와 같다
    public function store()
    {
        return [
            'exercises' => ['required', 'array', 'min:1'],
            'exercises.*.exercise_id' => ['required', 'integer', 'distinct'],
            'exercises.*.sets' => ['required', 'array', 'min:1'],
            'exercises.*.sets.*.weight' => ['required', 'numeric', 'decimal:0,1', 'min:0', 'max:' . RoutineSet::MAX_WEIGHT],
            'exercises.*.sets.*.reps' => ['required', 'integer', 'min:0', 'max:' . RoutineSet::MAX_REPS],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
