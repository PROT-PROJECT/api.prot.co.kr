<?php

namespace App\Models;

use App\Traits\UseMedia;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Spatie\MediaLibrary\HasMedia;

class Image extends BaseModel implements HasMedia
{
    use HasFactory, UseMedia;

    const UPLOAD_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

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
