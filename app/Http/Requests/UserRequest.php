<?php

namespace App\Http\Requests;

use App\Enums\WithdrawReason;
use App\Traits\ValidatesAdminAccounts;

class UserRequest extends BaseFormRequest
{
    // 닉네임에 줄바꿈, 제어 문자, 글 방향을 바꾸는 문자는 받지 않는다
    private const NICKNAME_CHARS = 'not_regex:/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    use ValidatesAdminAccounts;

    // 탈퇴 사유 필터는 회원 목록에만 있다 (16). 트레이너는 탈퇴 사유가 없다
    public function index()
    {
        if ($this->isAdmin) {
            return [
                ...$this->adminSuspendableAccountIndexRules(),
                'withdraw_reason' => ['nullable', WithdrawReason::ruleIn()],
            ];
        }

        return [];
    }

    // 회원은 닉네임만 정한다. 관리자는 이름도 고친다. 휴대폰은 로그인 식별자라 고치지 않는다
    public function update()
    {
        if ($this->isAdmin) {
            return [
                'nickname' => ['nullable', 'string', 'max:20', self::NICKNAME_CHARS],
            ];
        }

        return [
            'nickname' => ['required', 'string', 'max:20', self::NICKNAME_CHARS],
        ];
    }

    public function updateSuspension()
    {
        return $this->adminAccountSuspensionRules();
    }

    // 회원 탈퇴 사유는 하나만 고르고 고르지 않아도 된다. 기타를 골라도 글을 받지 않는다 (정해야할것 16-5)
    public function destroy()
    {
        if ($this->isAdmin) {
            return $this->adminAccountDestroyRules();
        }

        return [
            'withdraw_reason' => ['nullable', WithdrawReason::ruleIn()],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
