<?php

namespace App\Models;

use App\Traits\UseMedia;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Spatie\MediaLibrary\HasMedia;

class Image extends BaseModel implements HasMedia
{
    use HasFactory, UseMedia;

    // 업로드로 받는 이미지 형식 (svg 는 스크립트를 담을 수 있어 받지 않는다)
    const UPLOAD_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    // 업로드 1건의 최대 크기(KB)
    const MAX_UPLOAD_KILOBYTES = 10240;

    protected $collection = 'file';

    protected $appends = [
        "file",
    ];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('file')->singleFile();
    }
}
