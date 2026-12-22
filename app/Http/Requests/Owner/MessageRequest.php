<?php

namespace App\Http\Requests\Owner;

use App\Enums\MessageType;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\MessageRequest as UserMessageRequest;
use Illuminate\Validation\Rule;

// 대표 메시지 패널의 목록과 보내기. 글(빠른 답장 포함)과 첨부 파일을 받는다 (정해야할것 12-F)
class MessageRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [
            'type' => ['required', Rule::in([MessageType::TEXT, MessageType::FILE])],
            'body' => UserMessageRequest::bodyRules($this->needWhen('type', MessageType::TEXT)),
            'attachment_file' => UserMessageRequest::attachmentRules($this->needWhen('type', MessageType::FILE)),
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
