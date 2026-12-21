<?php

namespace App\Http\Requests\Trainer;

use App\Enums\MessageType;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\MessageRequest as UserMessageRequest;
use Illuminate\Validation\Rule;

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
