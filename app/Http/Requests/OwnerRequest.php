<?php

namespace App\Http\Requests;

use App\Traits\ValidatesAdminAccounts;

// 관리자 대표 계정 관리. 대표 본인의 가입, 로그인은 Owner\AuthRequest 를 쓴다
class OwnerRequest extends BaseFormRequest
{
    use ValidatesAdminAccounts;

    public function index()
    {
        return $this->adminAccountIndexRules();
    }

    // 관리자는 이름만 고친다. 휴대폰과 이메일은 가입 때 대표자가 인증하거나 넣은 값이라 고치지 않는다
    public function update()
    {
        return $this->adminAccountNameRules();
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
