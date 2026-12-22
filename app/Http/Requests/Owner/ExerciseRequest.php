<?php

namespace App\Http\Requests\Owner;

use App\Enums\BodyPart;
use App\Http\Requests\BaseFormRequest;
use App\Models\Exercise;
use Illuminate\Validation\Rule;

// 대표 웹 설정 보유 기구 탭의 운동 표. 트레이너는 Trainer\ExerciseRequest, 관리자는 ExerciseRequest 를 쓴다
class ExerciseRequest extends BaseFormRequest
{
    // 전체 탭은 ownership 을 보내지 않는다
    public function index()
    {
        return [
            'ownership' => ['nullable', Rule::in(Exercise::OWNERSHIPS)],
            'part' => ['nullable', BodyPart::ruleIn()],
            'word' => ['nullable', 'string', 'max:500'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
