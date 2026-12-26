<?php

namespace App\Http\Requests;

use App\Enums\LessonSatisfaction;
use App\Enums\SatisfactionKeyword;
use App\Models\Review;
use Closure;

// 회원 수업 만족도 응답 (회원앱 수업 만족도 화면의 [좋아요], [아쉬워요])
class LessonSatisfactionRequest extends BaseFormRequest
{
    const DISLIKE_KEYWORDS_MESSAGE = '아쉬워요에는 키워드를 선택할 수 없습니다.';

    public function update()
    {
        return [
            'satisfaction' => ['required', 'string', LessonSatisfaction::ruleIn()],
            'keywords' => ['sometimes', 'nullable', 'array', function (string $attribute, mixed $value, Closure $fail) {
                if ($this->satisfaction === LessonSatisfaction::DISLIKE && $value !== []) {
                    $fail(self::DISLIKE_KEYWORDS_MESSAGE);
                }
            }],
            'keywords.*' => ['required', 'string', 'distinct', SatisfactionKeyword::ruleIn()],
            'review' => ['sometimes', 'nullable', 'string', 'max:' . Review::MAX_LENGTH],
            'opinion' => ['sometimes', 'nullable', 'string', 'max:' . Review::MAX_LENGTH],
        ];
    }

    public function attributes(): array
    {
        return [
            'keywords' => '키워드',
            'keywords.*' => '키워드',
            'review' => '후기',
            'opinion' => '의견',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
