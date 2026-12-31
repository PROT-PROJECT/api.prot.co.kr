<?php

namespace App\Http\Requests\Owner;

use App\Enums\CenterTrainerStatus;
use App\Http\Requests\BaseFormRequest;

// 대표 웹 트레이너 관리 (트레이너 표, 정보 수정 모달). 관리자 소속은 CenterTrainerRequest, 트레이너 근무 센터는 Trainer\CenterTrainerRequest 를 쓴다
class CenterTrainerRequest extends BaseFormRequest
{
    // 상태 탭과 이름 검색. 회원 모달의 담당 트레이너 목록은 status ACTIVE, per_page 100 으로 부른다
    public function index()
    {
        return [
            'status' => ['nullable', CenterTrainerStatus::ruleIn()],
            'word' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /*
     * 정보 수정 모달의 이름(트레이너 계정 이름)과 상태 칸. 연락처는 트레이너 로그인 번호라 받지 않고,
     * 트레이너 계정에 이메일 칸이 없어 이메일도 받지 않는다 (정해야할것 11-J, 11-R)
     */
    public function update()
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'status' => ['required', CenterTrainerStatus::ruleIn()],
            'joined_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }

    public function messages(): array
    {
        return ['joined_on.before_or_equal' => '입사일은 미래 날짜로 정할 수 없습니다.'];
    }

    // 트레이너 소속의 joined_on 은 입사일이다 (공용 칸 이름은 명부의 가입일)
    public function attributes(): array
    {
        return ['joined_on' => '입사일'];
    }
}
