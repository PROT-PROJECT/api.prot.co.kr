<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Utils\Regex;

class LessonRecordRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function confirm()
    {
        return [
            'started_at' => ['required', 'string', 'regex:' . Regex::HOUR_MINUTE],
            'ended_at' => ['required', 'string', 'regex:' . Regex::HOUR_MINUTE_END, 'after:started_at'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
