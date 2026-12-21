<?php

namespace App\Http\Requests;

use App\Utils\Regex;

class ContactVerificationRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'contact' => ['required', 'string', 'max:20', Regex::MOBILE_RULE],
        ];
    }

    public function verify()
    {
        return [
            'contact' => ['required', 'string', 'max:20', Regex::MOBILE_RULE],
            'code' => ['required', 'string', 'max:10'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
