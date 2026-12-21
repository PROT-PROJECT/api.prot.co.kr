<?php

namespace App\Http\Requests\Trainer;

use App\Enums\AvailabilityRepeat;
use App\Enums\Weekday;
use App\Http\Requests\BaseFormRequest;
use App\Utils\Regex;
use Illuminate\Validation\Rule;

class AvailabilityRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function store()
    {
        return [
            'day' => ['required', Rule::in(Weekday::getDays())],
            'start_time' => ['required', 'string', 'regex:' . Regex::HOUR_MINUTE],
            'end_time' => ['required', 'string', 'regex:' . Regex::HOUR_MINUTE_END],
            'repeat_type' => ['required', AvailabilityRepeat::ruleIn()],
            'slot_minutes' => ['required', 'integer', 'min:10', 'max:240'],
            'ended_on' => ['nullable', 'required_unless:repeat_type,' . AvailabilityRepeat::THIS_WEEK, 'date_format:Y-m-d'],
            'notify_users' => ['required', 'boolean'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
