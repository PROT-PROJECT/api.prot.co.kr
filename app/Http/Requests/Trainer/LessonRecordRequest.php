<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Utils\Regex;

// 트레이너앱 지난 수업 기록 (Figma 수정본 1005:7633 작성할 수업 선택, 1005:21055 수업을 진행했나요?)
class LessonRecordRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 실제 수업 시간 (그 수업 예약 날짜의 시각 'HH:MM'). 끝나는 시각은 시작보다 뒤고, 자정에 끝나면 24:00 이다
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
