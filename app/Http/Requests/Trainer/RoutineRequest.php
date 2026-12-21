<?php

namespace App\Http\Requests\Trainer;

use App\Enums\BodyPart;
use App\Enums\RoutineDifficulty;
use App\Enums\RoutineSetType;
use App\Enums\Weekday;
use App\Http\Requests\BaseFormRequest;
use App\Models\Routine;
use App\Models\RoutineSet;
use App\Utils\Regex;
use Illuminate\Validation\Rule;

class RoutineRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'center_user_id' => ['required', 'integer'],
            'is_draft' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [
            'center_user_id' => ['required', 'integer'],
            ...$this->routineRules(),
        ];
    }

    public function update()
    {
        return [
            ...$this->routineRules(),
            'routine_exercises' => ['present', 'nullable', 'array'],
            'routine_exercises.*.id' => ['nullable', 'integer', 'distinct'],
            'routine_exercises.*.routine_sets.*.id' => ['nullable', 'integer', 'distinct'],
        ];
    }

    private function routineRules(): array
    {
        $savedRule = $this->resolve(!$this->boolean('is_draft'));
        $isStartAlarmOn = $this->boolean('is_start_alarm_on');
        $alarmRule = $this->resolve($isStartAlarmOn);

        return [
            'is_draft' => ['required', 'boolean'],
            'title' => ['required', 'string', 'max:50'],
            'body_part' => [$savedRule, BodyPart::ruleIn()],
            'difficulty' => [$savedRule, RoutineDifficulty::ruleIn()],
            'target_minutes' => [$savedRule, 'integer', 'min:1', 'max:999'],
            'memo' => ['nullable', 'string', 'max:' . Routine::MEMO_MAX_LENGTH],
            'repeat_weekdays' => [$alarmRule, 'array', ...($isStartAlarmOn ? ['min:1'] : [])],
            'repeat_weekdays.*' => ['required', 'string', Rule::in(Weekday::getDays()), 'distinct'],
            'is_start_alarm_on' => ['nullable', 'boolean'],
            'start_alarm_time' => [$alarmRule, 'string', 'regex:' . Regex::HOUR_MINUTE],
            'routine_exercises' => ['nullable', 'array'],
            'routine_exercises.*.exercise_id' => ['required', 'integer'],
            'routine_exercises.*.rest_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'routine_exercises.*.tempo' => ['nullable', 'string', 'max:30'],
            'routine_exercises.*.target_rpe' => ['nullable', 'integer', 'between:1,10'],
            'routine_exercises.*.comment' => ['nullable', 'string', 'max:300'],
            'routine_exercises.*.routine_sets' => ['required', 'array', 'min:1'],
            'routine_exercises.*.routine_sets.*.type' => ['required', RoutineSetType::ruleIn()],
            'routine_exercises.*.routine_sets.*.weight' => ['required', 'numeric', 'decimal:0,1', 'min:0', 'max:' . RoutineSet::MAX_WEIGHT],
            'routine_exercises.*.routine_sets.*.reps' => ['required', 'integer', 'min:0', 'max:' . RoutineSet::MAX_REPS],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
