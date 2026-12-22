<?php

namespace App\Traits;

use App\Enums\AccountStatus;
use Illuminate\Validation\Rule;

// 관리자 계정 관리(회원 UserRequest, 트레이너 TrainerRequest, 대표 OwnerRequest)가 같이 쓰는 검증 규칙
trait ValidatesAdminAccounts
{
    // 계정 목록에서 정렬할 수 있는 칸. 회원, 트레이너 목록은 여기에 탈퇴 시각을 더한다 (adminSuspendableAccountIndexRules)
    protected function adminAccountOrderColumns(): array
    {
        return ['id', 'name', 'created_at'];
    }

    // 계정 목록의 걸러내기와 정렬 (ApiController::filterAccounts)
    protected function adminAccountIndexRules(): array
    {
        return [
            'center_id' => ['nullable', 'integer'],
            'word' => ['nullable', 'string', 'max:500'],
            'started_at' => ['nullable', 'date'],
            'ended_at' => ['nullable', 'date'],
            'order_by' => ['nullable', Rule::in($this->adminAccountOrderColumns())],
            'order_direction' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 관리자가 고치는 이름. 휴대폰, 이메일, 트레이너 코드는 로그인과 연결에 쓰는 값이라 받지 않는다
    protected function adminAccountNameRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
        ];
    }

    // 이용을 정지할 수 있는 계정(회원, 트레이너) 목록. 상태(활동 중, 정지, 탈퇴) 탭과 탈퇴 시각 정렬을 더한다
    protected function adminSuspendableAccountIndexRules(): array
    {
        return [
            ...$this->adminAccountIndexRules(),
            'status' => ['nullable', AccountStatus::ruleIn()],
            'order_by' => ['nullable', Rule::in([...$this->adminAccountOrderColumns(), 'deleted_at'])],
        ];
    }

    // 이용 정지(1)와 정지 해제(0)
    protected function adminAccountSuspensionRules(): array
    {
        return [
            'is_suspended' => ['required', 'boolean'],
        ];
    }

    // 여럿 탈퇴 처리
    protected function adminAccountDestroyRules(): array
    {
        return [
            'ids' => ['required', 'array'],
            'ids.*' => ['required', 'integer'],
        ];
    }
}
