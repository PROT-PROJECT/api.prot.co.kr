<?php

namespace App\Http\Requests\Trainer;

use App\Enums\AvailabilityRepeat;
use App\Enums\Weekday;
use App\Http\Requests\BaseFormRequest;
use App\Utils\Regex;
use Illuminate\Validation\Rule;

// 트레이너 일정 (주간 일정, 가능시간 등록 시트). 회원은 AvailabilityRequest 를 쓴다
class AvailabilityRequest extends BaseFormRequest
{
    // 그 날짜가 든 주(월 ~ 일). 보내지 않으면 이번 주다
    public function index()
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /*
     * 요일 하나(MON ~ SUN), HH:MM 시작과 끝(끝은 24:00 까지), 예약 단위(시작 시각 간격, 분), 종료일 (정해야할것 07-5).
     * 첫 날짜는 서버가 정한다. 이번 주만은 종료일을 받지 않고 보내도 버린다. 회원에게 바뀐 시간 알림 스위치는 저장하지 않는 값이다
     */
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
            ...self::scopeRules(),
        ];
    }

    public function update()
    {
        return $this->store();
    }

    public function destroy()
    {
        return self::scopeRules();
    }

    // 반복 시간의 적용 범위. 없으면 반복 전체를 고친다 (예전 앱)
    private static function scopeRules(): array
    {
        return [
            'scope' => ['nullable', Rule::in(['ONCE', 'FOLLOWING'])],
            'occurrence_date' => ['nullable', 'required_with:scope', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
