<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ImageRequest;
use App\Models\Image;

class ImageController extends ApiController
{
    public function store(ImageRequest $request)
    {
        $image = Image::create();

        // 저장 이름은 추측할 수 없는 이름으로 짓는다 (UseMedia::addMediaFile)
        $media = $image->addMediaFile($request->file("file"), "file", "s3");

        // 에디터(InputEditor)가 응답 본문을 그대로 이미지 URL로 사용하므로 URL 문자열만 반환
        return response()->json($media->getFullUrl());
    }
}
