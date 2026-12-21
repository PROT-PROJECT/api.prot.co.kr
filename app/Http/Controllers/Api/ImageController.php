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

        $media = $image->addMediaFile($request->file("file"), "file", "s3");

        return response()->json($media->getFullUrl());
    }
}
