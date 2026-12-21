<?php

namespace App\Http\Requests\Owner;

use App\Enums\CenterHourType;
use App\Enums\Weekday;
use App\Http\Requests\BaseFormRequest;
use App\Utils\Regex;

class CenterHourRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'type' => ['required', CenterHourType::ruleIn()],
        ];
    }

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
