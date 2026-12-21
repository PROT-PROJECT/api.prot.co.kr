<?php

namespace App\Http\Requests;

use App\Enums\ClientPlatform;
use Illuminate\Validation\Rule;

class AppInstallRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'platform' => ['required', 'string', Rule::in(ClientPlatform::getAppValues())],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
