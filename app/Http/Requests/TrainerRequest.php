<?php

namespace App\Http\Requests;

use App\Enums\TrainerSpecialty;
use App\Models\TrainerProfile;
use App\Traits\ValidatesAdminAccounts;
use Illuminate\Validation\Rule;

// 회원 트레이너 전체 탐색, 이름 검색, 검색필터, 등록한 트레이너 (06). 관리자 트레이너 계정 관리
class TrainerRequest extends BaseFormRequest
{
    use ValidatesAdminAccounts;

    /*
     * 예약 가능 시간 조건은 시작 시각이 start_hour:00 이상 end_hour:00 미만인 칸이다. 슬라이더가 06 ~ 24 그대로면 보내지 않는다.
     * 경력 전체, 분야 없음은 값을 보내지 않는다. 분야는 여러 개 고를 수 있고 그중 하나라도 가진 트레이너가 나온다
     */
    public function index()
    {
        if ($this->isAdmin) {
            return $this->adminSuspendableAccountIndexRules();
        }

        return [
            'word' => ['nullable', 'string', 'max:50'],
            'specialties' => ['nullable', 'array'],
            'specialties.*' => ['required', TrainerSpecialty::ruleIn(), 'distinct'],
            'career_range' => ['nullable', Rule::in(array_keys(TrainerProfile::CAREER_RANGES))],
            'start_hour' => ['nullable', 'integer', 'between:6,23', 'required_with:end_hour'],
            'end_hour' => ['nullable', 'integer', 'between:7,24', 'gt:start_hour', 'required_with:start_hour'],
            'order_by' => ['nullable', 'in:satisfied_user_count,next_slot'],
            'is_mine' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 관리자는 이름만 고친다. 휴대폰과 트레이너 코드는 로그인과 회원 등록에 쓰는 값이라 고치지 않는다
    public function update()
    {
        return $this->adminAccountNameRules();
    }

    public function updateSuspension()
    {
        return $this->adminAccountSuspensionRules();
    }

    public function destroy()
    {
        return $this->adminAccountDestroyRules();
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
