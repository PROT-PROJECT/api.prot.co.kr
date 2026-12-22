<?php

namespace App\Http\Requests;

use App\Enums\LessonStatus;
use Illuminate\Validation\Rule;

// 회원 마이피티(다가오는 일정, 지난 수업), 수업일지확인과 관리자 수업 (isAdmin 분기). 트레이너는 Trainer\LessonRequest 를 쓴다
class LessonRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'trainer_id' => ['nullable', 'integer'],
                'center_user_id' => ['nullable', 'integer'],
                'status' => ['nullable', LessonStatus::ruleIn()],
                // 예정 시작 시각(scheduled_started_at) 기준 날짜. 끝 날짜는 그날 23:59:59 까지다
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,scheduled_started_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        // 다가오는 일정은 SCHEDULED(진행 중 수업도 나온다), 지난 수업은 COMPLETED. 없으면 취소하지 않은 모든 수업이다
        return [
            'status' => ['nullable', Rule::in([LessonStatus::SCHEDULED, LessonStatus::COMPLETED])],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 관리자가 데이터를 바로잡는 수정. 회원, 트레이너, 이용권, 회차는 받지 않는다 (수업일지의 작성자가 수업 트레이너다)
    public function update()
    {
        if ($this->isAdmin) {
            return [
                'status' => ['required', LessonStatus::ruleIn()],
                // 회원의 늦은 취소 표시 0, 1 (정해야할것 07-17). 0 으로 지우면 불이익이 없어진다. 보내지 않으면 지금 값 그대로다
                'is_late_canceled' => ['nullable', 'boolean'],
                'scheduled_started_at' => ['required', 'date'],
                'scheduled_ended_at' => ['required', 'date', 'after:scheduled_started_at'],
            ];
        }

        return [];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
