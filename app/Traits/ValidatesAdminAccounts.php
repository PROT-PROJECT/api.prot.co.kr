<?php

namespace App\Traits;

use App\Enums\AccountStatus;
use Illuminate\Validation\Rule;

trait ValidatesAdminAccounts
{
    protected function adminAccountOrderColumns(): array
    {
        return ['id', 'name', 'created_at'];
    }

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

    protected function adminAccountNameRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
        ];
    }

    protected function adminSuspendableAccountIndexRules(): array
    {
        return [
            ...$this->adminAccountIndexRules(),
            'status' => ['nullable', AccountStatus::ruleIn()],
            'order_by' => ['nullable', Rule::in([...$this->adminAccountOrderColumns(), 'deleted_at'])],
        ];
    }

    protected function adminAccountSuspensionRules(): array
    {
        return [
            'is_suspended' => ['required', 'boolean'],
        ];
    }

    protected function adminAccountDestroyRules(): array
    {
        return [
            'ids' => ['required', 'array'],
            'ids.*' => ['required', 'integer'],
        ];
    }
}
