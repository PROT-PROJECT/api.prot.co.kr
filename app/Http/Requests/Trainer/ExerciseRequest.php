<?php

namespace App\Http\Requests\Trainer;

use App\Enums\BodyPart;
use App\Http\Requests\BaseFormRequest;

// 트레이너 운동추가 목록과 기구 라이브러리 (부위 칩, 기구와 운동명 검색). 관리자는 ExerciseRequest, 대표 보유 기구 탭은 Owner\ExerciseRequest 를 쓴다
class ExerciseRequest extends BaseFormRequest
{
    // 부위 칩 전체는 part 를 보내지 않는다
    public function index()
    {
        return [
            'part' => ['nullable', BodyPart::ruleIn()],
            'word' => ['nullable', 'string', 'max:500'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
