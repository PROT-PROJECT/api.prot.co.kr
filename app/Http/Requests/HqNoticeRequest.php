<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class HqNoticeRequest extends BaseFormRequest
{
    public function store()
    {
        return [
            'title' => ['required', 'string', 'max:100'],
            'body' => ['required', 'string', 'max:2000'],
            'center_ids' => ['nullable', 'array'],
            'center_ids.*' => ['integer', Rule::exists('centers', 'id')->whereNull('deleted_at')],
            'starts_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:' . ($this->input('starts_on') ?: 'today')],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
