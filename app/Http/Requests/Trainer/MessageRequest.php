<?php

namespace App\Http\Requests\Trainer;

use App\Enums\MessageType;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\MessageRequest as UserMessageRequest;
use Illuminate\Validation\Rule;

// 트레이너 메시지 목록과 보내기. 글, 카메라 사진, 첨부 파일을 받는다 (정해야할것 12-F)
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
            'type' => ['required', Rule::in([MessageType::TEXT, MessageType::PHOTO, MessageType::FILE])],
            'body' => UserMessageRequest::bodyRules($this->needWhen('type', MessageType::TEXT)),
            'photo_img' => static::imageFileRules($this->needWhen('type', MessageType::PHOTO), $this->photo_img),
            'attachment_file' => UserMessageRequest::attachmentRules($this->needWhen('type', MessageType::FILE)),
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
