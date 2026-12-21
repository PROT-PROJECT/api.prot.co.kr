<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\CenterRequest as PublicCenterRequest;
use App\Utils\Regex;
use Illuminate\Validation\Rule;

class CenterRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'contact' => ['nullable', 'string', Regex::PHONE_RULE],
            'address' => ['required', 'string', 'max:255'],
            ...PublicCenterRequest::locationRules(),
            'introduction' => ['nullable', 'string', 'max:1000'],
            'facilities' => ['nullable', 'array'],
            'facilities.*' => ['required', 'string', 'max:20', 'distinct:ignore_case'],
            'logo_img' => $this->mediaRules($this->logo_img),
            'photo_imgs' => ['nullable', 'array'],
            'photo_imgs.*' => Rule::forEach(fn ($photoImg) => $this->mediaRules($photoImg)),
        ];
    }

    public function store()
    {
        return [
            'center_name' => ['required', 'string', 'max:50'],
            'business_number' => ['required', 'string', 'digits:10'],
            'address' => ['required', 'string', 'max:255'],
            ...PublicCenterRequest::locationRules(),
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
