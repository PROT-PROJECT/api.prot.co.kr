<?php

namespace App\Http\Requests;

use App\Enums\WithdrawReason;
use App\Traits\ValidatesAdminAccounts;

class UserRequest extends BaseFormRequest
{
    use ValidatesAdminAccounts;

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

    public function update()
    {
        if ($this->isAdmin) {
            return [
                'nickname' => ['nullable', 'string', 'max:20'],
            ];
        }

        return [
            'nickname' => ['required', 'string', 'max:20'],
        ];
    }

    public function updateSuspension()
    {
        return $this->adminAccountSuspensionRules();
    }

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
