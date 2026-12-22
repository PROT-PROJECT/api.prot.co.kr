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

// 트레이너 회원 루틴 목록과 회원 일지 작성 (운동추가, 세트 설정에서 고른 값을 저장하기, 임시저장이 한 번에 보낸다)
class RoutineRequest extends BaseFormRequest
{
    // 수업 루틴 선택(08)은 is_draft=0 으로 저장한 일지만 받는다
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

    /*
     * 받는 회원은 바꾸지 않는다. 보낸 id 의 운동, 세트는 고치고 id 가 없으면 만든다.
     * 실수로 빠진 요청 하나로 일지가 비지 않게 구성 운동 키는 꼭 보내고, 모두 지울 때는 빈 목록이나 빈 값을 보낸다 (정해야할것 09-J)
     * 앱은 모든 요청을 폼(multipart)으로 보내서 빈 배열을 실을 수 없어 빈 값(null)도 빈 목록으로 받는다
     */
    public function update()
    {
        return [
            ...$this->routineRules(),
            'routine_exercises' => ['present', 'nullable', 'array'],
            'routine_exercises.*.id' => ['nullable', 'integer', 'distinct'],
            'routine_exercises.*.routine_sets.*.id' => ['nullable', 'integer', 'distinct'],
        ];
    }

    /*
     * 임시저장(is_draft 1)은 일지 이름만 있으면 된다. 저장하기는 대상 부위, 난이도, 목표 시간(분)까지 있어야 한다 (정해야할것 09-E, 09-I).
     * 휴식(초), 템포, 목표 RPE 는 운동마다 받는다 (09-B). 무게는 0.5kg 단위까지라 소수 첫째 자리까지 받는다 (09-D)
     * 루틴 메모, 반복 요일, 시작 알림은 Figma 수정본 회원 일지 작성(1:12321)에 생긴 칸이다. 시작 알림을 켜면 반복 요일 하나 이상과 시각(HH:MM)이 있어야 한다.
     *   반복 요일은 폼 전송에서 빈 목록을 실을 수 없어 빈 값(null)으로도 받는다
     */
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
