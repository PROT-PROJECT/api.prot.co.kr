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
