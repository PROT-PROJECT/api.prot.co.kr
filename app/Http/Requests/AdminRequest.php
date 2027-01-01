<?php

namespace App\Http\Requests;

use App\Enums\AdminRole;
use App\Utils\Regex;

class AdminRequest extends BaseFormRequest
{
    public function login()
    {
        return [
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:500'],
            'code' => ['nullable', 'string', 'max:10'],
        ];
    }

    public function index()
    {
        return [
            'role' => ['nullable', AdminRole::ruleIn()],
            'word' => ['nullable', 'string', 'max:500'],
            'order_by' => ['nullable', 'in:id,name,created_at'],
            'order_direction' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', Regex::PASSWORD_RULE],
            'role' => ['required', AdminRole::ruleIn()],
        ];
    }

    public function update()
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'role' => ['sometimes', 'required', AdminRole::ruleIn()],
            'password' => ['nullable', 'string', Regex::PASSWORD_RULE],
        ];
    }

    public function destroy()
    {
        return [
            'ids' => ['required', 'array'],
            'ids.*' => ['required', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
