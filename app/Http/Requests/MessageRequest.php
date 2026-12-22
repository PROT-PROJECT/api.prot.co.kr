<?php

namespace App\Http\Requests;

use App\Enums\MessageType;
use App\Models\Image;
use App\Models\Message;
use Illuminate\Validation\Rule;

/*
 * 회원 메시지 목록과 보내기. 회원 대화에는 사진 버튼만 있어 글과 사진을 받는다 (정해야할것 12-F).
 * 트레이너(Trainer\MessageRequest), 대표(Owner\MessageRequest)가 같은 칸 규칙(bodyRules, attachmentRules, 사진은 imageFileRules)을 쓴다
 */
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
            // 회원 사진, 트레이너 카메라 사진. 남길 미디어({id})는 받지 않고 새 파일만 받는다
            'photo_img' => static::imageFileRules($this->needWhen('type', MessageType::PHOTO), $this->photo_img),
        ];
    }

    public static function bodyRules(string $requirement): array
    {
        return [$requirement, 'string', 'max:' . Message::BODY_MAX_LENGTH];
    }

    // 첨부 파일 (트레이너 첨부, 대표 첨부 +). 10MB 까지이고 브라우저에서 스크립트가 도는 형식과 Spatie 가 저장을 막는 형식은 받지 않는다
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
