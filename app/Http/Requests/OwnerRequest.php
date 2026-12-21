<?php

namespace App\Http\Requests;

use App\Traits\ValidatesAdminAccounts;

class OwnerRequest extends BaseFormRequest
{
    use ValidatesAdminAccounts;

    public function index()
    {
        return $this->adminAccountIndexRules();
    }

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
