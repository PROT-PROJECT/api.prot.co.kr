<?php

namespace App\Http\Requests;

use App\Enums\LessonStatus;
use Illuminate\Validation\Rule;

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
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,scheduled_started_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [
            'status' => ['nullable', Rule::in([LessonStatus::SCHEDULED, LessonStatus::COMPLETED])],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function update()
    {
        if ($this->isAdmin) {
            return [
                'status' => ['required', LessonStatus::ruleIn()],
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
