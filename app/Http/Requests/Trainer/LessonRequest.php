<?php

namespace App\Http\Requests\Trainer;

use App\Enums\LessonStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\Lesson;
use Illuminate\Validation\Rule;

// 트레이너 전체 일정, 회원별 PT 내역, 수업 루틴 선택의 수업 시작, 수업 진행 중의 수업 메모
class LessonRequest extends BaseFormRequest
{
    // 상태 칩은 전체(없음), 예정(SCHEDULED, 진행 중 수업도 나온다), 완료(COMPLETED)다. 회원은 담당 회원 명부 행 id 다
    public function index()
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in([LessonStatus::SCHEDULED, LessonStatus::COMPLETED])],
            'center_user_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            // 일정 달력의 날짜별 일지 미발송 건수를 셀 기간
            'unsent_from' => ['nullable', 'date_format:Y-m-d'],
            'unsent_to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    // 고른 회원 루틴 (09 수업 루틴 선택 목록의 저장한 일지)
    public function start()
    {
        return [
            'routine_id' => ['required', 'integer'],
        ];
    }

    // 빈 값으로 보내면 메모를 지운다
    public function memo()
    {
        return [
            'memo' => ['nullable', 'string', 'max:' . Lesson::MEMO_MAX_LENGTH],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
