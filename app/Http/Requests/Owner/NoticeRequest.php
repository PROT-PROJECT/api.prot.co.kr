<?php

namespace App\Http\Requests\Owner;

use App\Enums\NoticeStatus;
use App\Enums\NoticeType;
use App\Http\Requests\BaseFormRequest;
use App\Traits\ValidatesNotices;

class NoticeRequest extends BaseFormRequest
{
    use ValidatesNotices;

    public function index()
    {
        return [
            'type' => ['nullable', NoticeType::ruleIn()],
            'status' => ['nullable', NoticeStatus::ruleIn()],
            'word' => ['nullable', 'string', 'max:500'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return $this->noticeWriteRules();
    }

    public function update()
    {
        return $this->noticeWriteRules();
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
