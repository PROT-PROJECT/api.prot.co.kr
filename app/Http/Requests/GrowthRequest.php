<?php

namespace App\Http\Requests;

use App\Enums\MemberTitle;

class GrowthRequest extends BaseFormRequest
{
    public function updateRepresentativeTitle()
    {
        return [
            'representative_title' => ['required', 'string', MemberTitle::ruleIn()],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
