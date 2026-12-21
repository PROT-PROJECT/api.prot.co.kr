<?php

namespace App\Http\Requests\Trainer;

use App\Enums\LessonStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\Lesson;
use Illuminate\Validation\Rule;

class LessonRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in([LessonStatus::SCHEDULED, LessonStatus::COMPLETED])],
            'center_user_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function start()
    {
        return [
            'routine_id' => ['required', 'integer'],
        ];
    }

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
