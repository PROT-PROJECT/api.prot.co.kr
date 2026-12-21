<?php

namespace App\Http\Requests\Owner;

use App\Enums\InquiryStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\Inquiry;

class InquiryRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'status' => ['nullable', InquiryStatus::ruleIn()],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function answer()
    {
        return [
            'answer' => ['required', 'string', 'max:' . Inquiry::ANSWER_MAX_LENGTH],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
