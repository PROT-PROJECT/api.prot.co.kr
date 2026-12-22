<?php

namespace App\Http\Requests\Owner;

use App\Enums\CenterHourType;
use App\Enums\Weekday;
use App\Http\Requests\BaseFormRequest;
use App\Utils\Regex;

// 요일별 시간 (운영 시간 OPERATION, 상담 시간 CONSULTATION). 프론트는 HH:MM 모양만 맞추고 범위와 순서는 서버가 본다 (정해야할것 02-H)
class CenterHourRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'type' => ['required', CenterHourType::ruleIn()],
        ];
    }

    // 8줄을 한번에 저장한다. 휴무가 아닌 줄의 시작 < 끝은 요일 문구를 넣어 컨트롤러가 본다
    public function update()
    {
        return [
            'type' => ['required', CenterHourType::ruleIn()],
            'hours' => ['required', 'array', 'size:' . count(Weekday::getValues())],
            'hours.*.day' => ['required', 'string', Weekday::ruleIn(), 'distinct'],
            'hours.*.start_time' => ['required', 'string', 'regex:' . Regex::HOUR_MINUTE],
            'hours.*.end_time' => ['required', 'string', 'regex:' . Regex::HOUR_MINUTE_END],
            'hours.*.is_closed' => ['required', 'boolean'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
