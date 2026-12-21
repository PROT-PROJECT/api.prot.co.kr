<?php

namespace App\Http\Requests;

use App\Enums\MessageType;
use App\Models\Image;
use App\Models\Message;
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
            'type' => ['required', Rule::in([MessageType::TEXT, MessageType::PHOTO])],
            'body' => self::bodyRules($this->needWhen('type', MessageType::TEXT)),
            'photo_img' => static::imageFileRules($this->needWhen('type', MessageType::PHOTO), $this->photo_img),
        ];
    }

    public static function bodyRules(string $requirement): array
    {
        return [$requirement, 'string', 'max:' . Message::BODY_MAX_LENGTH];
    }

    public static function attachmentRules(string $requirement): array
    {
        return [
            $requirement,
            'file',
            'max:' . Image::MAX_UPLOAD_KILOBYTES,
            self::blockedExtensionRule(Message::BLOCKED_ATTACHMENT_EXTENSIONS, '보낼 수 없는 파일 형식입니다.'),
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
