<?php

namespace App\Http\Requests;

use App\Models\Image;
use Illuminate\Support\Arr;

class ImageRequest extends BaseFormRequest
{
    public function store()
    {
        $extensions = Arr::join(Image::UPLOAD_EXTENSIONS, ',');

        return [
            // mimes 는 파일 내용을, extensions 는 파일 이름을 본다. 내용만 이미지이고 이름이 .html 인 파일까지 막으려면 둘 다 필요하다
            // Spatie 가 저장을 막는 확장자(php, pl, cgi 등)는 다른 미디어 업로드와 같이 따로 막는다
            'file' => [
                'required',
                'file',
                "mimes:{$extensions}",
                "extensions:{$extensions}",
                'max:' . Image::MAX_UPLOAD_KILOBYTES,
                static::blockedExtensionRule([], '올릴 수 없는 파일 형식입니다.'),
            ],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
